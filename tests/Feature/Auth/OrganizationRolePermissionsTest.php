<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Droits des groupes propres à chaque organisation (02/12/2026) : l'Administrateur adapte les
 * droits d'un groupe pour sa seule organisation ; le catalogue commun reste le modèle par défaut.
 */
class OrganizationRolePermissionsTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Role $collaborator;

    private Company $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();

        $this->collaborator = Role::findByName('collaborateur', 'web');
        $this->other = Company::create(['name' => 'AUTRE CABINET', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
    }

    private function catalogue(): array
    {
        return $this->collaborator->permissions->pluck('name')->sort()->values()->all();
    }

    public function test_the_administrator_adapts_a_group_for_its_organisation_only(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $department = Department::create(['company_id' => $this->defaultCompanyId(), 'code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $member = $this->makeUser(RoleName::Collaborator, ['department_id' => $department->id]);
        $elsewhere = $this->makeUser(RoleName::Collaborator, ['company_id' => $this->other->id]);

        $permissions = collect($this->catalogue())->reject(fn ($p) => $p === 'documents.edit')->push('clients.manage')->values()->all();
        $this->actingAs($admin)->putJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation", ['permissions' => $permissions])
            ->assertOk()
            ->assertJsonPath('data.customized', true)
            ->assertJsonPath('message', 'Droits du groupe enregistrés pour votre organisation.');

        // Les membres de l'organisation reçoivent les droits adaptés, immédiatement.
        $this->newBrowser();
        $me = $this->actingAs($member)->getJson('/api/v1/auth/me')->assertOk()->json('data.permissions');
        $this->assertContains('clients.manage', $me);
        $this->assertNotContains('documents.edit', $me);
        $this->actingAs($member)->postJson('/api/v1/clients', ['name' => 'Client du collaborateur'])->assertCreated();

        // Les autres organisations gardent le catalogue commun.
        $this->newBrowser();
        $theirs = $this->actingAs($elsewhere)->getJson('/api/v1/auth/me')->json('data.permissions');
        $this->assertNotContains('clients.manage', $theirs);
        $this->assertContains('documents.edit', $theirs);
        $this->assertSame($this->catalogue(), Role::findByName('collaborateur', 'web')->permissions->pluck('name')->sort()->values()->all());

        $log = AuditLog::query()->where('event', AuditEvent::RoleCompanyPermissionsUpdated->value)->sole();
        $this->assertSame(['clients.manage'], $log->details['added']);
        $this->assertSame(['documents.edit'], $log->details['removed']);
    }

    public function test_the_catalogue_shows_the_adapted_rights_and_can_be_restored(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $this->actingAs($admin)->putJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation", ['permissions' => ['documents.download']])->assertOk();

        $catalog = $this->actingAs($admin)->getJson('/api/v1/admin/roles')->assertOk()->assertJsonPath('meta.can_customize', true);
        $row = collect($catalog->json('data'))->firstWhere('key', 'collaborateur');
        $this->assertTrue($row['customized']);
        $this->assertSame(['documents.download'], collect($row['permissions'])->pluck('key')->all());

        // Le Super Administrateur voit toujours le catalogue commun.
        $this->newBrowser();
        $platform = collect($this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/admin/roles')->assertJsonPath('meta.can_customize', false)->json('data'))->firstWhere('key', 'collaborateur');
        $this->assertFalse($platform['customized']);

        $this->newBrowser();
        $this->actingAs($admin)->deleteJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation")
            ->assertOk()->assertJsonPath('data.customized', false);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::RoleCompanyPermissionsReset->value)->count());
    }

    public function test_locked_groups_platform_rights_and_other_profiles_are_refused(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $locked = Role::findByName('admin_compagnie', 'web');
        $platformRole = Role::findByName('super_admin', 'web');

        $this->actingAs($admin)->putJson("/api/v1/admin/roles/{$locked->id}/organisation", ['permissions' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions' => 'verrouillés']);
        $this->actingAs($admin)->putJson("/api/v1/admin/roles/{$platformRole->id}/organisation", ['permissions' => []])->assertNotFound();
        $this->actingAs($admin)->putJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation", ['permissions' => ['companies.manage']])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions' => 'réservée à la plateforme']);

        $this->newBrowser();
        $this->actingAs($this->makeUser(RoleName::Director))->putJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation", ['permissions' => []])->assertForbidden();
        $this->newBrowser();
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->putJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation", ['permissions' => []])
            ->assertForbidden()->assertJsonPath('code', 'ORGANIZATION_REQUIRED');
    }

    public function test_extra_permissions_are_computed_from_the_adapted_group(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $member = $this->makeUser(RoleName::Collaborator);
        $this->actingAs($admin)->putJson("/api/v1/admin/roles/{$this->collaborator->id}/organisation", ['permissions' => ['documents.download']])->assertOk();

        // documents.upload n'est plus donné par le groupe adapté : il devient une habilitation supplémentaire.
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$member->id}/permissions", ['permissions' => ['documents.upload', 'documents.download']])
            ->assertOk()->assertJsonPath('data.extra_permissions', ['documents.upload']);
    }
}
