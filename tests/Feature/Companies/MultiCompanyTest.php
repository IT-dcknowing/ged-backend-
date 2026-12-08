<?php

namespace Tests\Feature\Companies;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\Exercise;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\DocumentReferentialService;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Étape A : plusieurs compagnies isolées (décisions M1 à M3 du 27/11/2026).
 *
 * Les assertions faites hors requête lisent la base sans filtre (withoutGlobalScopes),
 * car le compte connecté dans le test filtrerait aussi ces lectures.
 */
class MultiCompanyTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Company $dck;

    private Company $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();

        $this->dck = Company::query()->where('code', 'DCK')->sole();
        $this->other = Company::create(['name' => 'AUTRE CABINET', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
        app(FolderService::class)->ensureReferenceTree();
    }

    private function adminOf(Company $company, array $attributes = []): User
    {
        return $this->makeUser(RoleName::CompanyAdmin, ['company_id' => $company->id] + $attributes);
    }

    private function clientOf(Company $company, string $code, string $name): Client
    {
        $client = Client::create(['company_id' => $company->id, 'code' => $code, 'name' => $name, 'is_active' => true]);
        app(FolderService::class)->createForClient($client);

        return $client;
    }

    /* ------------------------------------------------------------ socle */

    public function test_the_existing_data_belongs_to_dc_knowing(): void
    {
        $this->assertSame('DC-KNOWING', $this->dck->name);
        $this->assertTrue($this->dck->is_active);
        $this->assertSame(9, Folder::withoutGlobalScopes()->where('company_id', $this->other->id)->whereNull('parent_id')->count());
        $this->assertSame(9, Folder::withoutGlobalScopes()->where('company_id', $this->dck->id)->whereNull('parent_id')->count());
    }

    public function test_the_current_user_profile_exposes_the_company(): void
    {
        $this->actingAs($this->adminOf($this->dck))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.company.code', 'DCK')
            ->assertJsonPath('data.company.name', 'DC-KNOWING');

        $this->actingAs($this->makeUser(RoleName::SuperAdmin))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.company', null);
    }

    /* ------------------------------------------------------------ isolation */

    public function test_a_company_never_sees_the_departments_of_another(): void
    {
        Department::create(['company_id' => $this->dck->id, 'code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $foreign = Department::create(['company_id' => $this->other->id, 'code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);

        $admin = $this->adminOf($this->dck);

        $this->actingAs($admin)->getJson('/api/v1/departments')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson("/api/v1/departments/{$foreign->id}")->assertNotFound();
        $this->actingAs($admin)->patchJson("/api/v1/departments/{$foreign->id}", ['name' => 'Piratage'])->assertNotFound();

        $this->assertSame('Comptabilité', Department::withoutGlobalScopes()->find($foreign->id)->name);
    }

    public function test_the_same_department_code_can_exist_in_two_companies(): void
    {
        Department::create(['company_id' => $this->other->id, 'code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);

        $this->actingAs($this->adminOf($this->dck))
            ->postJson('/api/v1/departments', ['code' => 'DEP-01', 'name' => 'Comptabilité'])
            ->assertCreated();

        $this->assertSame(2, Department::withoutGlobalScopes()->where('code', 'DEP-01')->count());
    }

    public function test_a_company_never_sees_the_clients_folders_or_exercises_of_another(): void
    {
        $this->clientOf($this->dck, 'CLI-0001', 'CLIENT DCK');
        $foreign = $this->clientOf($this->other, 'CLI-0001', 'CLIENT AUTRE');
        $foreignExercise = app(ExerciseService::class)->open($foreign, 2026, null);
        $foreignFolder = Folder::withoutGlobalScopes()->where('client_id', $foreign->id)->where('kind', 'client')->sole();

        $admin = $this->adminOf($this->dck);

        $this->actingAs($admin)->getJson('/api/v1/clients')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'CLIENT DCK');
        $this->actingAs($admin)->getJson("/api/v1/clients/{$foreign->id}")->assertNotFound();
        $this->actingAs($admin)->patchJson("/api/v1/clients/{$foreign->id}", ['name' => 'PIRATAGE'])->assertNotFound();
        $this->actingAs($admin)->getJson("/api/v1/folders/{$foreignFolder->id}")->assertNotFound();
        $this->actingAs($admin)->getJson("/api/v1/exercises/{$foreignExercise->id}")->assertNotFound();
        $this->actingAs($admin)->getJson('/api/v1/exercises')->assertOk()->assertJsonCount(0, 'data');

        // Racines : uniquement l'arborescence de sa compagnie.
        $roots = collect($this->actingAs($admin)->getJson('/api/v1/folders')->assertOk()->json('data'));
        $this->assertTrue($roots->every(fn ($f) => Folder::withoutGlobalScopes()->find($f['id'])->company_id === $this->dck->id));
    }

    public function test_client_codes_are_numbered_per_company(): void
    {
        $dckDepartment = Department::create(['company_id' => $this->dck->id, 'code' => 'DEP-01', 'name' => 'Compta', 'is_active' => true]);
        $otherDepartment = Department::create(['company_id' => $this->other->id, 'code' => 'DEP-01', 'name' => 'Compta', 'is_active' => true]);

        $this->actingAs($this->adminOf($this->dck))
            ->postJson('/api/v1/clients', ['name' => 'Premier client', 'department_ids' => [$dckDepartment->id]])
            ->assertCreated()->assertJsonPath('data.code', 'CLI-0001');

        $otherAdmin = $this->adminOf($this->other);
        $this->actingAs($otherAdmin)
            ->postJson('/api/v1/clients', ['name' => 'Premier client autre', 'department_ids' => [$otherDepartment->id]])
            ->assertCreated()->assertJsonPath('data.code', 'CLI-0001');
        $this->actingAs($otherAdmin)
            ->postJson('/api/v1/clients', ['name' => 'Second client autre', 'department_ids' => [$otherDepartment->id]])
            ->assertCreated()->assertJsonPath('data.code', 'CLI-0002');

        // Le dossier et l'exercice du client sont créés dans sa compagnie.
        $client = Client::withoutGlobalScopes()->where('name', 'SECOND CLIENT AUTRE')->sole();
        $this->assertSame($this->other->id, Folder::withoutGlobalScopes()->where('client_id', $client->id)->value('company_id'));
        $this->assertSame($this->other->id, Exercise::withoutGlobalScopes()->where('client_id', $client->id)->value('company_id'));
    }

    public function test_a_client_cannot_be_attached_to_a_department_of_another_company(): void
    {
        $foreignDepartment = Department::create(['company_id' => $this->other->id, 'code' => 'DEP-01', 'name' => 'Compta', 'is_active' => true]);

        $this->actingAs($this->adminOf($this->dck))
            ->postJson('/api/v1/clients', ['name' => 'Client', 'department_ids' => [$foreignDepartment->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['department_ids.0']);
    }

    public function test_document_types_are_separated_by_company(): void
    {
        $this->actingAs($this->adminOf($this->other))
            ->postJson('/api/v1/companies', [])->assertForbidden();

        $codes = collect($this->actingAs($this->makeUser(RoleName::GedManager))->getJson('/api/v1/document-types')->assertOk()->json('data'))
            ->pluck('id');
        $this->assertTrue($codes->every(fn ($id) => DocumentType::withoutGlobalScopes()->find($id)->company_id === $this->dck->id));
    }

    /* ------------------------------------------------------------ comptes */

    public function test_a_company_administrator_only_manages_the_accounts_of_their_company(): void
    {
        $admin = $this->adminOf($this->dck);
        $foreign = $this->makeUser(RoleName::Collaborator, ['company_id' => $this->other->id]);
        $platform = $this->makeUser(RoleName::SuperAdmin);

        $emails = collect($this->actingAs($admin)->getJson('/api/v1/admin/users')->assertOk()->json('data'))->pluck('email');
        $this->assertNotContains($foreign->email, $emails);
        $this->assertNotContains($platform->email, $emails);

        $this->actingAs($admin)->getJson("/api/v1/admin/users/{$foreign->id}")->assertNotFound();
        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$foreign->id}/deactivate")->assertNotFound();
        $this->actingAs($admin)->getJson("/api/v1/admin/users/{$platform->id}")->assertNotFound();
        $this->assertTrue($foreign->fresh()->is_active);
    }

    public function test_a_company_administrator_creates_accounts_in_their_company_only(): void
    {
        $admin = $this->adminOf($this->dck);

        $this->actingAs($admin)->postJson('/api/v1/admin/users', [
            'name' => 'Nouveau collaborateur', 'email' => 'nouveau@exemple.test', 'role' => 'collaborateur',
        ])->assertCreated()->assertJsonPath('data.company.code', 'DCK');

        $this->actingAs($admin)->postJson('/api/v1/admin/users', [
            'name' => 'Intrus', 'email' => 'intrus@exemple.test', 'role' => 'super_admin',
        ])->assertUnprocessable()->assertJsonValidationErrors(['role']);

        $this->actingAs($admin)->postJson('/api/v1/admin/users', [
            'name' => 'Ailleurs', 'email' => 'ailleurs@exemple.test', 'role' => 'collaborateur', 'company_id' => $this->other->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
    }

    public function test_the_last_active_company_administrator_of_a_company_is_protected(): void
    {
        $admin = $this->adminOf($this->dck);
        $platform = $this->makeUser(RoleName::SuperAdmin);
        $this->adminOf($this->other);

        $this->actingAs($platform)->postJson("/api/v1/admin/users/{$admin->id}/deactivate")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user' => 'au moins un Administrateur de compagnie actif']);

        $this->adminOf($this->dck);
        $this->actingAs($platform)->postJson("/api/v1/admin/users/{$admin->id}/deactivate")->assertOk();
    }

    /* ------------------------------------------------------------ plateforme */

    public function test_the_platform_super_administrator_sees_no_company_content(): void
    {
        $this->clientOf($this->dck, 'CLI-0001', 'CLIENT DCK');
        $platform = $this->makeUser(RoleName::SuperAdmin);

        // Fonctions des organisations refusées côté serveur, même appelées directement (04/12/2026).
        foreach (['/api/v1/clients', '/api/v1/folders', '/api/v1/departments', '/api/v1/exercises', '/api/v1/explorer/tree?space=cabinet', '/api/v1/validations', '/api/v1/settings', '/api/v1/search?q=client'] as $uri) {
            $this->actingAs($platform)->getJson($uri)->assertForbidden()->assertJsonPath('code', 'ORGANIZATION_REQUIRED');
        }
        $this->actingAs($platform)->postJson('/api/v1/clients', ['name' => 'Client', 'department_ids' => [1]])->assertForbidden();
        $this->actingAs($platform)->postJson('/api/v1/departments', ['name' => 'Département Géographique'])->assertForbidden();
        $this->assertSame(0, Department::withoutGlobalScopes()->where('name', 'Département Géographique')->count());

        // Ses fonctions d'administration de la plateforme restent ouvertes.
        foreach (['/api/v1/companies', '/api/v1/admin/users', '/api/v1/admin/roles', '/api/v1/admin/audit-logs', '/api/v1/dashboard'] as $uri) {
            $this->actingAs($platform)->getJson($uri)->assertOk();
        }
    }

    public function test_the_super_administrator_creates_a_company_with_its_tree_and_referentials(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);

        $response = $this->actingAs($platform)->postJson('/api/v1/companies', [
            'code' => 'nvc', 'name' => 'Nouveau cabinet', 'email' => 'contact@nouveau.test', 'type' => 'cabinet',
        ])->assertCreated()
            ->assertJsonPath('data.code', 'NVC')
            ->assertJsonPath('data.type', 'cabinet')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.users_count', 0);

        $companyId = $response->json('data.id');
        $this->assertSame(9, Folder::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('parent_id')->count());
        // 39 types du cabinet, plus les types de l'entreprise rangés dans les rubriques du cabinet (04/12/2026)
        // et le type « Document partagé avec tous » (07/12/2026).
        $this->assertSame(55, DocumentType::withoutGlobalScopes()->where('company_id', $companyId)->count());
        $this->assertTrue(DocumentType::withoutGlobalScopes()->where('company_id', $companyId)->where('code', 'DEVIS')->exists());
        // Départements par défaut d'un cabinet (02/12/2026).
        $this->assertSame(['AUDIT', 'COMPTA', 'FISCAL', 'JURIDIQUE', 'SOCIAL'], Department::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('code')->pluck('code')->all());
        $this->assertSame(
            'NVC',
            AuditLog::query()->where('event', AuditEvent::CompanyCreated->value)->sole()->details['company']['code'],
        );

        $this->actingAs($platform)->getJson('/api/v1/companies')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_the_referential_codes_fit_the_database_columns(): void
    {
        // SQLite ne contrôle pas la longueur des colonnes : le contrôle est fait ici (catégorie 20, type 10).
        $all = DocumentReferentialService::REFERENTIAL + DocumentReferentialService::ENTREPRISE;
        foreach ($all as $categoryCode => [, , $types]) {
            $this->assertLessThanOrEqual(20, mb_strlen($categoryCode), $categoryCode);

            foreach ($types as [$typeCode]) {
                $this->assertLessThanOrEqual(10, mb_strlen($typeCode), $typeCode);
                $this->assertStringNotContainsString('_', $typeCode, 'Le « _ » sépare les éléments du nom de fichier.');
            }
        }
    }

    public function test_company_codes_are_validated_unique_and_final(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);

        $this->actingAs($platform)->postJson('/api/v1/companies', ['code' => 'D_K', 'name' => 'X'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($platform)->postJson('/api/v1/companies', ['code' => 'DCK', 'name' => 'Doublon'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($platform)->patchJson("/api/v1/companies/{$this->other->id}", ['code' => 'NEW'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);

        $this->actingAs($platform)->patchJson("/api/v1/companies/{$this->other->id}", ['name' => 'Autre cabinet renommé'])
            ->assertOk()->assertJsonPath('data.name', 'Autre cabinet renommé')->assertJsonPath('data.code', 'AUT');
    }

    public function test_the_super_administrator_creates_the_administrator_of_a_company(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);

        Notification::fake();
        $response = $this->actingAs($platform)->postJson("/api/v1/companies/{$this->other->id}/administrators", [
            'name' => 'Admin Autre', 'email' => 'admin.autre@exemple.test',
        ])->assertCreated()
            ->assertJsonPath('data.role.key', 'admin_compagnie')
            ->assertJsonPath('data.company.code', 'AUT');

        $response->assertJsonMissingPath('temporary_password')->assertJsonPath('credentials_sent', null);
        $this->assertIsString($this->credentialsSentTo('admin.autre@exemple.test'));
        $this->assertSame($this->other->id, User::where('email', 'admin.autre@exemple.test')->value('company_id'));

        $this->actingAs($platform)->getJson("/api/v1/companies/{$this->other->id}")
            ->assertOk()->assertJsonPath('data.administrators.0.email', 'admin.autre@exemple.test');
    }

    public function test_the_super_administrator_must_choose_the_company_of_a_new_account(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);

        $this->actingAs($platform)->postJson('/api/v1/admin/users', [
            'name' => 'Sans compagnie', 'email' => 'sans@exemple.test', 'role' => 'collaborateur',
        ])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);

        $this->actingAs($platform)->postJson('/api/v1/admin/users', [
            'name' => 'Avec compagnie', 'email' => 'avec@exemple.test', 'role' => 'collaborateur', 'company_id' => $this->other->id,
        ])->assertCreated()->assertJsonPath('data.company.code', 'AUT');

        $this->actingAs($platform)->postJson('/api/v1/admin/users', [
            'name' => 'Second super admin', 'email' => 'super2@exemple.test', 'role' => 'super_admin',
        ])->assertCreated()->assertJsonPath('data.company', null);
    }

    public function test_only_the_super_administrator_manages_companies(): void
    {
        foreach ([RoleName::CompanyAdmin, RoleName::Director, RoleName::GedManager] as $role) {
            $this->actingAs($this->makeUser($role))->getJson('/api/v1/companies')->assertForbidden();
        }
    }

    /* ------------------------------------------------------------ désactivation */

    public function test_deactivating_a_company_blocks_its_accounts(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);
        $member = $this->makeUser(RoleName::Collaborator, ['company_id' => $this->other->id, 'email' => 'membre@autre.test']);
        $this->insertSession($member, 'session-membre');

        $this->actingAs($platform)->postJson("/api/v1/companies/{$this->other->id}/deactivate")
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(0, $this->sessionCount($member));

        // Session encore ouverte côté navigateur : refusée avec un code dédié.
        $this->newBrowser();
        $this->actingAs($member)->getJson('/api/v1/clients')
            ->assertUnauthorized()->assertJsonPath('code', 'COMPANY_DISABLED');

        // Nouvelle connexion refusée.
        $this->newBrowser();
        $this->attemptLogin('membre@autre.test')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'La compagnie de ce compte est désactivée']);

        $this->nextRequest();
        $this->actingAs($platform)->postJson("/api/v1/companies/{$this->other->id}/activate")
            ->assertOk()->assertJsonPath('data.is_active', true);
        $this->newBrowser();
        $this->attemptLogin('membre@autre.test')->assertOk();
    }

    /* ------------------------------------------------------------ journal */

    public function test_each_company_reads_only_its_own_journal(): void
    {
        $dckAdmin = $this->adminOf($this->dck, ['name' => 'Admin DCK']);
        $otherAdmin = $this->adminOf($this->other, ['name' => 'Admin Autre']);
        $dckAdmin->givePermissionTo('journal.view');

        $this->actingAs($dckAdmin)->postJson('/api/v1/departments', ['code' => 'DEP-A', 'name' => 'Dep A'])->assertCreated();
        $this->actingAs($otherAdmin)->postJson('/api/v1/departments', ['code' => 'DEP-B', 'name' => 'Dep B'])->assertCreated();

        $events = collect($this->actingAs($dckAdmin)->getJson('/api/v1/admin/audit-logs?event=admin.department.created')->assertOk()->json('data'));
        $this->assertCount(1, $events);
        $this->assertSame('DEP-A', $events->first()['details']['department']['code']);

        $all = collect($this->actingAs($this->makeUser(RoleName::SuperAdmin))
            ->getJson('/api/v1/admin/audit-logs?event=admin.department.created')->assertOk()->json('data'));
        $this->assertCount(2, $all);
    }
}
