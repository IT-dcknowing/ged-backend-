<?php

namespace Tests\Feature\DocumentTypes;

use App\Models\DocumentCategory;
use App\Models\DocumentType;
use App\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

class DocumentTypeManagementTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_list_document_types_returns_all_types(): void
    {
        $gedManager = $this->makeUser(RoleName::GedManager);

        DocumentCategory::create(['code' => 'ESSAIS', 'name' => 'Pièces comptables']);
        $cat = DocumentCategory::where('code', 'ESSAIS')->sole();
        DocumentType::create([
            'document_category_id' => $cat->id,
            'code' => 'TST',
            'name' => 'Facture',
            'requires_validation' => false,
        ]);

        $this->actingAs($gedManager)
            ->getJson('/api/v1/document-types')
            ->assertOk()
            ->assertJsonFragment(['code' => 'TST'])
            ->assertJsonFragment(['code' => 'FACT-ACH']);
    }

    public function test_create_document_type_requires_settings_documentary(): void
    {
        $collaborator = $this->makeUser(RoleName::Collaborator);
        $gedManager = $this->makeUser(RoleName::GedManager);

        $cat = DocumentCategory::create(['code' => 'ESSAIS', 'name' => 'Pièces comptables']);

        $this->actingAs($collaborator)
            ->postJson('/api/v1/document-types', [
                'document_category_id' => $cat->id,
                'code' => 'TST',
                'target' => 'ex/pc/aut',
                'name' => 'Facture',
            ])
            ->assertForbidden();

        $this->actingAs($gedManager)
            ->postJson('/api/v1/document-types', [
                'document_category_id' => $cat->id,
                'code' => 'TST',
                'target' => 'ex/pc/aut',
                'name' => 'Facture',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('document_types', ['code' => 'TST']);
    }

    public function test_compute_name_returns_formatted_filename(): void
    {
        $gedManager = $this->makeUser(RoleName::GedManager);

        $this->actingAs($gedManager)
            ->postJson('/api/v1/document-types/compute-name', [
                'document_date' => '2026-01-15',
                'client_code' => 'CLI-0001',
                'type_code' => 'FACT-ACH',
                'tiers' => 'Orange CI',
                'label' => 'Abonnement fibre mars',
            ])
            ->assertOk()
            ->assertJsonPath('file_name', '2026-01-15_CLI-0001_FACT-ACH_Orange-CI_Abonnement-fibre-mars.pdf');
    }

    public function test_compute_name_uses_cab_and_divers_for_the_cabinet(): void
    {
        $gedManager = $this->makeUser(RoleName::GedManager);

        $this->actingAs($gedManager)
            ->postJson('/api/v1/document-types/compute-name', [
                'document_date' => '2026-03-10',
                'type_code' => 'MODELE',
                'label' => 'Lettre de mission type',
                'extension' => 'DOCX',
            ])
            ->assertOk()
            ->assertJsonPath('file_name', '2026-03-10_CAB_MODELE_Divers_Lettre-de-mission-type.docx');
    }

    public function test_unique_code_enforced(): void
    {
        $gedManager = $this->makeUser(RoleName::GedManager);
        $cat = DocumentCategory::create(['code' => 'ESSAIS', 'name' => 'Pièces comptables']);

        $this->actingAs($gedManager)
            ->postJson('/api/v1/document-types', [
                'document_category_id' => $cat->id,
                'code' => 'TST',
                'target' => 'ex/pc/aut',
                'name' => 'Facture',
            ])
            ->assertCreated();

        $this->actingAs($gedManager)
            ->postJson('/api/v1/document-types', [
                'document_category_id' => $cat->id,
                'code' => 'TST',
                'target' => 'ex/pc/aut',
                'name' => 'Autre facture',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    public function test_guided_deposit_restores_missing_referential(): void
    {
        $collaborator = $this->makeUser(RoleName::Collaborator);
        $companyId = $this->defaultCompanyId();

        // Base reprise sans référentiel : aucun type ni catégorie pour la compagnie.
        DocumentType::withoutGlobalScopes()->where('company_id', $companyId)->delete();
        DocumentCategory::withoutGlobalScopes()->where('company_id', $companyId)->delete();

        $codes = array_column($this->actingAs($collaborator)->getJson('/api/v1/explorer/types')->assertOk()->json('data'), 'code');

        $this->assertContains('FACT-ACH', $codes);
        $this->assertContains('DIR', $codes);
    }

    public function test_guided_deposit_keeps_deactivated_types_hidden(): void
    {
        $collaborator = $this->makeUser(RoleName::Collaborator);

        // Tous les types désactivés volontairement : la liste reste vide, rien n'est recréé.
        DocumentType::withoutGlobalScopes()->where('company_id', $this->defaultCompanyId())->update(['is_active' => false]);

        $this->actingAs($collaborator)->getJson('/api/v1/explorer/types')->assertOk()->assertJsonCount(0, 'data');
    }
}
