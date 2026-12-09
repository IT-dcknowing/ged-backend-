<?php

namespace Tests\Feature\Companies;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\Company;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Organisation\DocumentReferentialService;
use App\Services\Organisation\FolderService;
use App\Support\DocumentTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Organisations de type « entreprise » (02/12/2026) : paramétrage automatique (services, Espace
 * Entreprise, référentiel), modules propres aux cabinets refusés, documents par service, validation
 * par le responsable du service, isolation avec les autres organisations.
 */
class EnterpriseOrganizationTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Company $acme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $platform = $this->makeUser(RoleName::SuperAdmin);
        $id = $this->actingAs($platform)->postJson('/api/v1/companies', ['code' => 'acme', 'name' => 'ACME Industries', 'type' => 'entreprise'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'entreprise')
            ->assertJsonPath('data.type_label', 'Entreprise')
            ->json('data.id');
        $this->acme = Company::query()->findOrFail($id);
    }

    private function department(string $code): Department
    {
        return Department::withoutGlobalScopes()->where('company_id', $this->acme->id)->where('code', $code)->firstOrFail();
    }

    private function serviceFolder(string $code): Folder
    {
        return Folder::withoutGlobalScopes()->where('company_id', $this->acme->id)->where('department_id', $this->department($code)->id)->whereNull('model_key')->firstOrFail();
    }

    private function member(RoleName $role, ?string $department = null): User
    {
        return $this->makeUser($role, ['company_id' => $this->acme->id, 'department_id' => $department ? $this->department($department)->id : null]);
    }

    private function deposit(User $user, Folder $folder, string $type, string $label)
    {
        return $this->actingAs($user)->post('/api/v1/documents', [
            'space' => 'cabinet',
            'document_type_id' => DocumentType::withoutGlobalScopes()->where('company_id', $this->acme->id)->where('code', $type)->value('id'),
            'folder_id' => $folder->id,
            'document_date' => '2026-03-15',
            'tiers' => 'Fournisseur SA',
            'label' => $label,
            'files' => [UploadedFile::fake()->createWithContent('f.txt', $label.' '.uniqid())],
        ], ['Accept' => 'application/json']);
    }

    public function test_an_enterprise_is_configured_for_its_own_activity(): void
    {
        $this->assertSame(['ACH', 'COM', 'DG', 'FIN', 'JUR', 'RH'], Department::withoutGlobalScopes()->where('company_id', $this->acme->id)->orderBy('code')->pluck('code')->all());

        $roots = Folder::withoutGlobalScopes()->where('company_id', $this->acme->id)->whereNull('parent_id')->orderBy('position')->pluck('name')->all();
        $this->assertSame(['Direction générale', 'Administratif', 'Finances et comptabilité', 'Juridique', 'Commercial', 'Ressources humaines', 'Contrats', 'Qualité et conformité', 'Modèles', 'Services', 'Partagés avec tous'], $roots);
        $this->assertSame(0, Folder::withoutGlobalScopes()->where('company_id', $this->acme->id)->where('space', 'client')->count());
        $this->assertSame('CABINET/Services/Finances', $this->serviceFolder('FIN')->path);

        $types = DocumentType::withoutGlobalScopes()->where('company_id', $this->acme->id)->pluck('code');
        $this->assertTrue($types->contains('CONTRAT'));
        $this->assertFalse($types->contains('DECL-TVA'));
        // Tous les types de la plateforme qui ont un dossier dans l'arborescence (04/12/2026) : ceux
        // de l'entreprise, plus les types du cabinet rangés dans des rubriques internes communes.
        $expected = array_sum(array_map(fn ($category) => count($category[2]), DocumentReferentialService::ENTREPRISE));
        $this->assertGreaterThan($expected, $types->count());
        $this->assertSame($types->count(), $types->unique()->count());
        $targets = array_column(DocumentTree::targets(OrganizationType::Entreprise), 'key');
        $this->assertSame([], DocumentType::withoutGlobalScopes()->where('company_id', $this->acme->id)->whereNotIn('target', $targets)->pluck('code')->all());
    }

    public function test_cabinet_modules_are_hidden_and_refused_for_an_enterprise(): void
    {
        $admin = $this->member(RoleName::CompanyAdmin);

        $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.company.type', 'entreprise')
            ->assertJsonPath('data.company.modules', ['services'])
            ->assertJsonPath('data.company.internal_space_label', 'Espace Entreprise');

        foreach (['/api/v1/clients', '/api/v1/exercises', '/api/v1/archives', '/api/v1/archives/summary', '/api/v1/permanent-folders'] as $url) {
            $this->actingAs($admin)->getJson($url)->assertForbidden()->assertJsonPath('code', 'MODULE_UNAVAILABLE');
        }
        $this->actingAs($admin)->postJson('/api/v1/clients', ['name' => 'Client'])->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/explorer/tree?space=client&client_id=1')->assertForbidden();

        $tree = $this->actingAs($admin)->getJson('/api/v1/explorer/tree?space=cabinet')->assertOk();
        $this->assertContains('Contrats', collect($tree->json('data'))->pluck('name')->all());

        // Un cabinet garde tous ses modules.
        $this->actingAs($this->makeUser(RoleName::CompanyAdmin))->getJson('/api/v1/clients')->assertOk();
    }

    public function test_documents_are_named_with_the_enterprise_code_and_the_type_is_fixed(): void
    {
        $admin = $this->member(RoleName::CompanyAdmin);
        $this->member(RoleName::Director); // autre valideur que le déposant

        $this->deposit($admin, $this->serviceFolder('FIN'), 'FACT-FRS', 'Facture energie')->assertCreated()
            ->assertJsonPath('data.0.name', '2026-03-15_ACME_FACT-FRS_Fournisseur-SA_Facture-energie.txt');

        $this->actingAs($admin)->post('/api/v1/documents', [
            'space' => 'client', 'client_id' => 1, 'document_type_id' => 1, 'document_date' => '2026-03-15',
            'files' => [UploadedFile::fake()->createWithContent('f.txt', 'x')],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['space']);

        $platform = $this->makeUser(RoleName::SuperAdmin);
        $this->actingAs($platform)->patchJson("/api/v1/companies/{$this->acme->id}", ['type' => 'cabinet'])
            ->assertUnprocessable()->assertJsonValidationErrors(['type']);
        $this->actingAs($platform)->postJson('/api/v1/companies', ['code' => 'SANS', 'name' => 'Sans type'])
            ->assertUnprocessable()->assertJsonValidationErrors(['type']);
    }

    public function test_service_folders_are_visible_to_their_service_only(): void
    {
        $finance = $this->member(RoleName::Collaborator, 'FIN');
        $admin = $this->member(RoleName::CompanyAdmin);

        $names = fn (User $user) => collect($this->actingAs($user)->getJson('/api/v1/explorer/tree?space=cabinet')->assertOk()->json('data'))->pluck('name')->all();

        $this->assertContains('Finances', $names($finance));
        $this->assertNotContains('Ressources humaines', array_slice($names($finance), 10));
        $this->assertNotContains('Achats', $names($finance));
        $this->assertContains('Achats', $names($admin));
        // Confidentialité (07/12/2026) : rubriques sensibles réservées à la Direction et aux habilités.
        $this->assertNotContains('Contrats', $names($finance));
        $this->assertNotContains('Administratif', $names($finance));
        $this->assertContains('Modèles', $names($finance));
        $this->assertContains('Partagés avec tous', $names($finance));
        $this->assertContains('Contrats', $names($admin));

        // Dossier d'un autre service : contenu refusé.
        $this->actingAs($finance)->getJson('/api/v1/explorer/documents?folder_id='.$this->serviceFolder('ACH')->id)->assertForbidden();
    }

    public function test_the_service_manager_validates_documents_of_the_service(): void
    {
        $collaborator = $this->member(RoleName::Collaborator, 'FIN');
        $financeManager = $this->member(RoleName::DepartmentManager, 'FIN');
        $otherManager = $this->member(RoleName::DepartmentManager, 'ACH');

        $id = $this->deposit($collaborator, $this->serviceFolder('FIN'), 'FACT-FRS', 'Facture a valider')->assertCreated()
            ->assertJsonPath('data.0.status', Document::STATUS_PENDING)->json('data.0.id');

        $this->assertSame(1, UserNotification::query()->where('user_id', $financeManager->id)->where('kind', 'document.submitted')->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $otherManager->id)->count());

        $this->actingAs($otherManager)->postJson("/api/v1/documents/{$id}/approve")->assertForbidden();
        $this->actingAs($financeManager)->postJson("/api/v1/documents/{$id}/approve")->assertOk();
        $this->assertSame(Document::STATUS_APPROVED, Document::withoutGlobalScopes()->find($id)->status);
    }

    public function test_new_and_renamed_services_get_their_folder(): void
    {
        $admin = $this->member(RoleName::CompanyAdmin);

        $id = $this->actingAs($admin)->postJson('/api/v1/departments', ['code' => 'IT', 'name' => 'Informatique'])->assertCreated()->json('data.id');
        $folder = Folder::withoutGlobalScopes()->where('department_id', $id)->firstOrFail();
        $this->assertSame('CABINET/Services/Informatique', $folder->path);

        $this->actingAs($admin)->patchJson("/api/v1/departments/{$id}", ['name' => 'Systèmes d\'information'])->assertOk();
        $this->assertSame('CABINET/Services/Systèmes d\'information', $folder->fresh()->path);
    }

    public function test_a_service_name_cannot_pose_as_a_sub_folder_of_another_service(): void
    {
        $admin = $this->member(RoleName::CompanyAdmin);

        // « Finance/Paie » donnerait le chemin du sous-dossier « Paie » du service Finance.
        $this->actingAs($admin)->postJson('/api/v1/departments', ['code' => 'PAIE', 'name' => 'Finance/Paie'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'barre oblique']);
        $this->actingAs($admin)->patchJson("/api/v1/departments/{$this->department('FIN')->id}", ['name' => 'Achats\\Stocks'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'barre oblique']);

        // Service créé avant l'interdiction : son dossier n'utilise jamais la barre oblique.
        $legacy = Department::withoutGlobalScopes()->create(['company_id' => $this->acme->id, 'code' => 'OLD', 'name' => 'Finance/Paie', 'is_active' => true]);
        $folder = app(FolderService::class)->ensureServiceFolder($legacy);
        $this->assertSame('Finance-Paie', $folder->name);
        $this->assertStringEndsWith('/Services/Finance-Paie', $folder->path);
    }

    public function test_the_enterprise_dashboard_shows_services_instead_of_clients(): void
    {
        $admin = $this->member(RoleName::CompanyAdmin);
        $this->member(RoleName::Director); // autre valideur que le déposant
        $this->deposit($admin, $this->serviceFolder('FIN'), 'FACT-FRS', 'Facture tableau de bord')->assertCreated();

        $data = $this->actingAs($admin)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.organization_type', 'entreprise')->json('data');

        $keys = collect($data['kpis'])->pluck('key')->all();
        $this->assertSame(['services', 'documents', 'pending', 'rejected', 'month', 'contracts'], $keys);
        $this->assertSame(6, collect($data['kpis'])->firstWhere('key', 'services')['value']);
        $this->assertSame(1, collect($data['departments'])->firstWhere('code', 'FIN')['documents']);
        $this->assertSame(0, collect($data['departments'])->firstWhere('code', 'ACH')['documents']);
        $this->assertStringNotContainsString('exercice', mb_strtolower(json_encode($data['alerts'])));

        // Collaborateur (04/12/2026) : ni « Services actifs », ni la liste des autres services.
        $this->newBrowser();
        $collaborator = $this->actingAs($this->member(RoleName::Collaborator, 'FIN'))->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertNotContains('services', collect($collaborator['kpis'])->pluck('key')->all());
        $this->assertSame(['FIN'], collect($collaborator['departments'])->pluck('code')->all());

        // Un cabinet garde ses indicateurs clients et exercices.
        $this->newBrowser();
        $cabinet = $this->actingAs($this->makeUser(RoleName::CompanyAdmin))->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertContains('clients', collect($cabinet['kpis'])->pluck('key')->all());
    }

    public function test_organisations_of_different_types_stay_isolated(): void
    {
        $acmeAdmin = $this->member(RoleName::CompanyAdmin);
        $this->member(RoleName::Director); // autre valideur que le déposant
        $cabinetAdmin = $this->makeUser(RoleName::CompanyAdmin);
        $acmeDoc = $this->deposit($acmeAdmin, $this->serviceFolder('FIN'), 'FACT-FRS', 'Confidentiel ACME')->assertCreated()->json('data.0.id');

        $this->actingAs($cabinetAdmin)->getJson("/api/v1/documents/{$acmeDoc}")->assertNotFound();
        $this->actingAs($cabinetAdmin)->getJson('/api/v1/search?q=Confidentiel')->assertOk()->assertJsonCount(0, 'documents');
        $this->assertNotContains('Services', collect($this->actingAs($cabinetAdmin)->getJson('/api/v1/explorer/tree?space=cabinet')->json('data'))->pluck('name')->all());
    }
}
