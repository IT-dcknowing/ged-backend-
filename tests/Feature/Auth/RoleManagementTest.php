<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Services\Organisation\FolderService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Étape D, décision M3 : groupes composés depuis l'interface, portée, habilitations supplémentaires.
 */
class RoleManagementTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function department(string $code): Department
    {
        // Organisation indiquée : les données sont créées pendant que le Super Administrateur est connecté.
        $department = new Department(['code' => $code, 'name' => 'Département '.$code, 'is_active' => true]);
        $department->forceFill(['company_id' => Company::query()->value('id')])->save();

        return $department;
    }

    private function client(string $code, Department $department): Client
    {
        $client = new Client(['code' => $code, 'name' => 'CLIENT '.$code, 'is_active' => true]);
        $client->forceFill(['company_id' => $department->company_id])->save();
        $client->departments()->attach($department->id);

        return $client;
    }

    public function test_the_catalogue_lists_groups_with_scope_lock_and_modules(): void
    {
        $response = $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/admin/roles')->assertOk();
        $roles = collect($response->json('data'))->keyBy('key');

        $this->assertCount(8, $roles);
        $this->assertSame('departement', $roles['collaborateur']['scope']);
        $this->assertSame('nominatif', $roles['stagiaire']['scope']);
        $this->assertTrue($roles['super_admin']['locked']);
        $this->assertTrue($roles['admin_compagnie']['locked']);
        $this->assertFalse($roles['directeur']['locked']);
        $this->assertTrue($roles['directeur']['is_system']);
        $this->assertContains('Espaces restreints', $response->json('meta.modules'));
        $this->assertTrue($response->json('meta.can_manage'));

        $companyView = $this->actingAs($this->makeUser(RoleName::CompanyAdmin))->getJson('/api/v1/admin/roles')->assertOk();
        $this->assertCount(7, $companyView->json('data'));
        $this->assertFalse($companyView->json('meta.can_manage'));
    }

    public function test_the_super_administrator_creates_a_group_used_by_a_company(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);

        $this->actingAs($platform)->postJson('/api/v1/admin/roles', [
            'key' => 'assistant_compta',
            'label' => 'Assistant comptable',
            'description' => 'Saisie des pièces',
            'scope' => 'departement',
            'permissions' => ['documents.upload', 'documents.download'],
        ])->assertCreated()
            ->assertJsonPath('data.key', 'assistant_compta')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.scope', 'departement');

        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::RoleCreated->value)->count());

        // L'administrateur de compagnie attribue ce groupe ; sa portée s'applique.
        $compta = $this->department('DEP-01');
        $fiscal = $this->department('DEP-02');
        $this->client('CLI-0001', $compta);
        $this->client('CLI-0002', $fiscal);

        $this->actingAs($this->makeUser(RoleName::CompanyAdmin))->postJson('/api/v1/admin/users', [
            'name' => 'Assistante', 'email' => 'assistante@exemple.test', 'role' => 'assistant_compta', 'department_id' => $compta->id,
        ])->assertCreated()->assertJsonPath('data.role.label', 'Assistant comptable');

        $assistant = User::where('email', 'assistante@exemple.test')->sole();
        // Le mot de passe temporaire serait à changer avant toute autre action.
        $assistant->forceFill(['must_change_password' => false])->save();
        $this->actingAs($assistant)->getJson('/api/v1/clients')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'CLI-0001');
    }

    public function test_a_group_with_company_scope_sees_every_client(): void
    {
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->postJson('/api/v1/admin/roles', [
            'key' => 'controle_qualite', 'label' => 'Contrôle qualité', 'scope' => 'cabinet', 'permissions' => ['documents.download'],
        ])->assertCreated();

        $this->client('CLI-0001', $this->department('DEP-01'));
        $this->client('CLI-0002', $this->department('DEP-02'));

        $user = $this->makeUser(RoleName::Collaborator);
        $user->syncRoles(['controle_qualite']);

        $this->actingAs($user->fresh())->getJson('/api/v1/clients')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_only_the_super_administrator_manages_groups_and_never_with_platform_permissions(): void
    {
        $this->actingAs($this->makeUser(RoleName::CompanyAdmin))->postJson('/api/v1/admin/roles', [
            'key' => 'groupe_test', 'label' => 'Test', 'scope' => 'nominatif',
        ])->assertForbidden();

        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->postJson('/api/v1/admin/roles', [
            'key' => 'groupe_test', 'label' => 'Test', 'scope' => 'nominatif', 'permissions' => ['companies.manage'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['permissions' => 'réservée à la plateforme']);

        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->postJson('/api/v1/admin/roles', [
            'key' => 'Mauvais Code', 'label' => 'Test', 'scope' => 'nominatif',
        ])->assertUnprocessable()->assertJsonValidationErrors(['key']);
    }

    public function test_system_group_permissions_change_but_locked_rights_scope_and_code_do_not(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);
        $director = Role::findByName('directeur', 'web');

        // Le Directeur perd l'accès aux RH : l'espace disparaît de son arborescence.
        app(FolderService::class)->ensureReferenceTree();
        $permissions = collect(RoleName::Director->permissions())->map->value->reject(fn ($p) => $p === 'espaces.rh')->values()->all();
        $this->actingAs($platform)->patchJson("/api/v1/admin/roles/{$director->id}", ['permissions' => $permissions])->assertOk();

        $roots = collect($this->actingAs($this->makeUser(RoleName::Director))->getJson('/api/v1/folders')->json('data'))->pluck('path');
        $this->assertContains('CABINET/Direction', $roots);
        $this->assertNotContains('CABINET/Ressources humaines', $roots);
        $this->assertContains('espaces.rh', AuditLog::query()->where('event', AuditEvent::RoleUpdated->value)->sole()->details['removed']);

        $locked = Role::findByName('admin_compagnie', 'web');
        $this->actingAs($platform)->patchJson("/api/v1/admin/roles/{$locked->id}", ['permissions' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions' => 'verrouillés']);
        $this->actingAs($platform)->patchJson("/api/v1/admin/roles/{$director->id}", ['scope' => 'nominatif'])
            ->assertUnprocessable()->assertJsonValidationErrors(['scope']);
        $this->actingAs($platform)->patchJson("/api/v1/admin/roles/{$director->id}", ['key' => 'autre'])
            ->assertUnprocessable()->assertJsonValidationErrors(['key']);
    }

    public function test_the_seeder_never_overwrites_a_group_edited_from_the_interface(): void
    {
        $director = Role::findByName('directeur', 'web');
        $director->revokePermissionTo('journal.view');

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertFalse($director->fresh()->hasPermissionTo('journal.view'));
        $this->assertTrue(Role::findByName('admin_compagnie', 'web')->hasPermissionTo('users.manage'));
    }

    public function test_members_are_listed_within_the_company(): void
    {
        $this->makeUser(RoleName::Auditor, ['name' => 'Auditeur Interne']);
        $other = Company::create(['name' => 'AUTRE', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
        $this->makeUser(RoleName::Auditor, ['name' => 'Auditeur Autre', 'company_id' => $other->id]);
        $role = Role::findByName('auditeur', 'web');

        $names = collect($this->actingAs($this->makeUser(RoleName::CompanyAdmin))->getJson("/api/v1/admin/roles/{$role->id}/members")->assertOk()->json('data'))->pluck('name');
        $this->assertSame(['Auditeur Interne'], $names->all());

        $this->assertCount(2, $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson("/api/v1/admin/roles/{$role->id}/members")->json('data'));
    }

    public function test_extra_permissions_are_granted_to_a_company_account(): void
    {
        app(FolderService::class)->ensureReferenceTree();
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $collaborator = $this->makeUser(RoleName::Collaborator);

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$collaborator->id}/permissions", ['permissions' => ['espaces.direction', 'documents.upload']])
            ->assertOk()->assertJsonPath('data.extra_permissions', ['espaces.direction']);

        $roots = collect($this->actingAs($collaborator->fresh())->getJson('/api/v1/folders')->json('data'))->pluck('path');
        $this->assertContains('CABINET/Direction', $roots);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::UserPermissionsUpdated->value)->count());

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$collaborator->id}/permissions", ['permissions' => ['roles.manage']])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions']);

        $this->actingAs($this->makeUser(RoleName::Director))->putJson("/api/v1/admin/users/{$collaborator->id}/permissions", ['permissions' => []])
            ->assertForbidden();
    }

    public function test_the_login_rules_are_listed(): void
    {
        $rules = collect($this->actingAs($this->makeUser(RoleName::CompanyAdmin))->getJson('/api/v1/admin/login-rules')->assertOk()->json('data'))->keyBy('key');

        $this->assertSame('8 à 64 caractères', $rules['password_length']['value']);
        $this->assertStringContainsString('5 échecs', $rules['lockout']['value']);
        $this->assertStringContainsString('2 précédents', $rules['password_history']['value']);
    }

    public function test_a_custom_group_without_members_can_be_deleted_but_system_and_used_groups_cannot(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);
        $id = $this->actingAs($platform)->postJson('/api/v1/admin/roles', [
            'key' => 'assistant_compta', 'label' => 'Assistant comptable', 'scope' => 'departement', 'permissions' => ['documents.upload'],
        ])->assertCreated()->json('data.id');

        // Groupe utilisé (02/12/2026) : ses membres sont déplacés dans le groupe de remplacement choisi.
        $member = $this->makeUser(RoleName::Collaborator);
        $member->syncRoles(['assistant_compta']);
        $this->actingAs($platform)->deleteJson("/api/v1/admin/roles/{$id}")
            ->assertUnprocessable()->assertJsonValidationErrors(['replacement' => '1 membre(s)']);
        $this->actingAs($platform)->deleteJson("/api/v1/admin/roles/{$id}", ['replacement' => 'super_admin'])
            ->assertUnprocessable()->assertJsonValidationErrors(['replacement']);

        $this->actingAs($platform)->deleteJson("/api/v1/admin/roles/{$id}", ['replacement' => 'stagiaire'])
            ->assertOk()->assertJsonPath('message', 'Groupe supprimé.');
        $this->assertDatabaseMissing('roles', ['name' => 'assistant_compta']);
        $this->assertSame('stagiaire', $member->fresh()->roleName()?->value);
        $log = AuditLog::query()->where('event', AuditEvent::RoleDeleted->value)->sole();
        $this->assertSame('assistant_compta', $log->details['role']);
        $this->assertSame(['documents.upload'], $log->details['permissions']);
        $this->assertSame(1, $log->details['members_moved']);
        $this->assertSame('stagiaire', $log->details['replacement']);

        // Rôle système : jamais supprimé.
        $director = Role::findByName('directeur', 'web');
        $this->actingAs($platform)->deleteJson("/api/v1/admin/roles/{$director->id}")
            ->assertUnprocessable()->assertJsonValidationErrors(['role' => 'système']);
        $this->assertDatabaseHas('roles', ['name' => 'directeur']);

        // Réservé au Super Administrateur.
        $other = Role::create(['name' => 'groupe_libre', 'guard_name' => 'web']);
        $this->actingAs($this->makeUser(RoleName::CompanyAdmin))->deleteJson("/api/v1/admin/roles/{$other->id}")->assertForbidden();
        $this->assertDatabaseHas('roles', ['name' => 'groupe_libre']);
    }
}
