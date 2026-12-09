<?php

namespace Tests\Feature\Folders;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Confidentialité de l'espace interne (07/12/2026, série 2, points 5 et 9) : rubriques « tous » ou
 * « restreintes », habilitations nominatives, partage avec tous confirmé, contrôlé côté serveur
 * partout (arborescence, documents, aperçu, téléchargement, recherche, dépôt, déplacement).
 */
class RubricConfidentialityTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
    }

    private function rubric(string $key): Folder
    {
        return Folder::query()->where('space', 'cabinet')->where('model_key', 'cab/'.$key)->sole();
    }

    private function deposit(User $user, string $type, ?Folder $folder = null, string $label = 'Note interne')
    {
        return $this->actingAs($user)->post('/api/v1/documents', array_filter([
            'space' => 'cabinet',
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'folder_id' => $folder?->id,
            'document_date' => '2026-11-03',
            'label' => $label,
            'files' => [UploadedFile::fake()->createWithContent(uniqid().'.pdf', "%PDF-1.4\n% {$label} ".uniqid()."\n%%EOF\n")],
        ]), ['Accept' => 'application/json']);
    }

    /** @return list<string> */
    private function rubrics(User $user): array
    {
        return collect($this->actingAs($user)->getJson('/api/v1/explorer/tree?space=cabinet')->assertOk()->json('data'))
            ->whereNull('parent_id')->pluck('name')->values()->all();
    }

    public function test_a_collaborator_sees_only_open_rubrics_and_never_the_content_of_a_restricted_one(): void
    {
        $director = $this->makeUser(RoleName::Director);
        $ged = $this->makeUser(RoleName::GedManager);
        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $id = $this->deposit($ged, 'FIN', null, 'Budget confidentiel')->assertCreated()->json('data.0.id');

        $this->assertSame(['Modèles', 'Documentation', 'Partagés avec tous'], $this->rubrics($collaborator));
        $this->assertContains('Finance cabinet', $this->rubrics($director));

        // Aucun accès au contenu, quel que soit le chemin (identifiant connu compris).
        $finance = $this->rubric('fin');
        $this->actingAs($collaborator)->getJson("/api/v1/explorer/documents?folder_id={$finance->id}")->assertForbidden();
        $this->actingAs($collaborator)->getJson("/api/v1/documents/{$id}")->assertForbidden();
        $this->actingAs($collaborator)->get("/api/v1/documents/{$id}/preview")->assertForbidden();
        $this->actingAs($collaborator)->get("/api/v1/documents/{$id}/download")->assertForbidden();
        $this->actingAs($collaborator)->getJson("/api/v1/folders/{$finance->id}")->assertForbidden();
        $this->assertSame([], $this->actingAs($collaborator)->getJson('/api/v1/search?q=Budget')->assertOk()->json('documents'));
        $this->assertNotSame([], $this->actingAs($director)->getJson('/api/v1/search?q=Budget')->assertOk()->json('documents'));

        // Ni dépôt dans la rubrique restreinte ; dépôt possible dans une rubrique ouverte.
        $this->deposit($collaborator, 'FIN', $finance)->assertUnprocessable()->assertJsonValidationErrors(['folder_id' => 'périmètre']);
        $this->deposit($collaborator, 'MODELE')->assertCreated();
    }

    public function test_an_explicit_grant_opens_a_restricted_rubric_and_its_mode_decides_the_deposit(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $intern = $this->makeUser(RoleName::Intern);
        $finance = $this->rubric('fin');

        // Stagiaire : rubriques ouvertes en consultation, jamais de dépôt sans accès nominatif.
        $this->assertNotContains('Finance cabinet', $this->rubrics($intern));
        $this->deposit($intern, 'MODELE')->assertUnprocessable();

        $targets = $this->actingAs($admin)->getJson('/api/v1/admin/access-grants/targets')->assertOk()->json('internal_folders');
        $this->assertContains('CABINET/Finance cabinet', array_column($targets, 'path'));
        $this->assertNotContains('CABINET/Modèles', array_column($targets, 'path'));

        $this->actingAs($admin)->postJson('/api/v1/admin/access-grants', [
            'user_id' => $intern->id, 'type' => 'folder', 'target_id' => $finance->id, 'mode' => 'depot',
        ])->assertCreated();

        $this->assertContains('Finance cabinet', $this->rubrics($intern));
        $this->actingAs($intern)->getJson("/api/v1/explorer/documents?folder_id={$finance->id}")->assertOk();
        $this->deposit($intern, 'FIN', $finance)->assertCreated();
        // La Direction reste fermée.
        $this->assertNotContains('Direction', $this->rubrics($intern));
    }

    public function test_a_folder_shown_only_for_navigation_does_not_reveal_its_document_count(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $intern = $this->makeUser(RoleName::Intern);
        $finance = $this->rubric('fin');
        $this->deposit($admin, 'FIN', $finance, 'Budget confidentiel')->assertCreated();
        $sub = $this->actingAs($admin)->postJson('/api/v1/folders', ['parent_id' => $finance->id, 'name' => 'Notes partagées'])->assertCreated()->json('data.id');
        $this->actingAs($admin)->postJson('/api/v1/admin/access-grants', [
            'user_id' => $intern->id, 'type' => 'folder', 'target_id' => $sub, 'mode' => 'consultation',
        ])->assertCreated();

        $count = fn (User $user) => collect($this->actingAs($user)->getJson('/api/v1/explorer/tree?space=cabinet')->assertOk()->json('data'))
            ->firstWhere('id', $finance->id)['documents_count'] ?? null;

        // Audit de sécurité (09/12/2026) : la rubrique parente s'affiche pour atteindre le sous-dossier
        // ouvert nommément, sans dire combien de documents elle contient.
        $this->assertSame(1, $count($admin));
        $this->newBrowser();
        $this->assertSame(0, $count($intern));
    }

    public function test_the_access_level_of_a_rubric_is_set_in_the_settings_and_journaled(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $commercial = $this->rubric('com');
        $sub = app(FolderService::class)->create($commercial, 'Propositions 2026', $ged);

        $rubrics = collect($this->actingAs($ged)->getJson('/api/v1/settings')->assertOk()->json('rubrics'))->keyBy('name');
        $this->assertSame('restreint', $rubrics['Commercial']['access_level']);
        $this->assertTrue($rubrics['Partagés avec tous']['locked']);

        $this->actingAs($collaborator)->patchJson("/api/v1/settings/rubrics/{$commercial->id}", ['access_level' => 'tous'])->assertForbidden();
        $this->actingAs($ged)->patchJson('/api/v1/settings/rubrics/'.$this->rubric('shr')->id, ['access_level' => 'restreint'])
            ->assertUnprocessable()->assertJsonValidationErrors(['access_level']);
        $this->actingAs($ged)->patchJson("/api/v1/settings/rubrics/{$sub->id}", ['access_level' => 'tous'])
            ->assertUnprocessable()->assertJsonValidationErrors(['access_level']);

        $this->actingAs($ged)->patchJson("/api/v1/settings/rubrics/{$commercial->id}", ['access_level' => 'tous'])->assertOk();
        $this->assertSame('tous', $sub->fresh()->access_level);
        $this->assertContains('Commercial', $this->rubrics($collaborator));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::FolderAccessChanged->value)->count());
    }

    public function test_sharing_a_confidential_document_with_everyone_requires_a_confirmation(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $shared = $this->rubric('shr');
        $id = $this->deposit($ged, 'FIN', null, 'Tarifs 2026')->assertCreated()->json('data.0.id');

        $this->actingAs($ged)->postJson("/api/v1/documents/{$id}/move", ['destination_id' => $shared->id])
            ->assertStatus(409)->assertJsonPath('code', 'SHARE_CONFIRMATION_REQUIRED');
        $this->assertSame($this->rubric('fin')->id, Document::query()->find($id)->folder_id);
        $this->actingAs($collaborator)->getJson("/api/v1/documents/{$id}")->assertForbidden();

        $this->actingAs($ged)->postJson("/api/v1/documents/{$id}/move", ['destination_id' => $shared->id, 'confirm_share' => true])->assertOk();
        $this->actingAs($collaborator)->getJson("/api/v1/documents/{$id}")->assertOk();
        $this->assertTrue(AuditLog::query()->where('event', AuditEvent::DocumentMoved->value)->sole()->details['shared_with_all']);

        // D'une rubrique ouverte à une autre : pas de confirmation.
        $model = $this->deposit($ged, 'MODELE', null, 'Lettre type')->assertCreated()->json('data.0.id');
        $this->actingAs($ged)->postJson("/api/v1/documents/{$model}/move", ['destination_id' => $shared->id])->assertOk();

        // Lot : confirmation demandée avant de déplacer quoi que ce soit.
        $a = $this->deposit($ged, 'FIN', null, 'Note A')->json('data.0.id');
        $this->actingAs($ged)->postJson('/api/v1/documents/bulk/move', ['ids' => [$a], 'destination_id' => $shared->id])
            ->assertStatus(409)->assertJsonPath('code', 'SHARE_CONFIRMATION_REQUIRED');
        $this->assertSame($this->rubric('fin')->id, Document::query()->find($a)->folder_id);
        $this->actingAs($ged)->postJson('/api/v1/documents/bulk/move', ['ids' => [$a], 'destination_id' => $shared->id, 'confirm_share' => true])->assertOk();
        $this->assertSame($shared->id, Document::query()->find($a)->folder_id);
    }

    public function test_a_moved_folder_takes_the_confidentiality_of_its_new_place(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $folder = app(FolderService::class)->create($this->rubric('fin'), 'Budgets', $ged);
        $this->assertSame('restreint', $folder->access_level);

        $this->actingAs($ged)->postJson("/api/v1/folders/{$folder->id}/move", ['destination_id' => $this->rubric('shr')->id])
            ->assertStatus(409)->assertJsonPath('code', 'SHARE_CONFIRMATION_REQUIRED');
        $this->actingAs($ged)->postJson("/api/v1/folders/{$folder->id}/move", ['destination_id' => $this->rubric('shr')->id, 'confirm_share' => true])->assertOk();
        $this->assertSame('tous', $folder->fresh()->access_level);

        // Retour dans une rubrique restreinte : de nouveau restreint, sans confirmation.
        $this->actingAs($ged)->postJson("/api/v1/folders/{$folder->id}/move", ['destination_id' => $this->rubric('qua')->id])->assertOk();
        $this->assertSame('restreint', $folder->fresh()->access_level);
    }

    public function test_a_new_rubric_is_open_unless_a_company_wide_account_restricts_it(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);

        $this->actingAs($ged)->postJson('/api/v1/folders', ['space' => 'cabinet', 'name' => 'Juridique', 'access_level' => 'restreint'])
            ->assertCreated()->assertJsonPath('data.access_level', 'restreint');
        $this->assertNotContains('Juridique', $this->rubrics($collaborator));

        $this->actingAs($ged)->postJson('/api/v1/folders', ['space' => 'cabinet', 'name' => 'Vie du cabinet'])
            ->assertCreated()->assertJsonPath('data.access_level', 'tous');
        $this->assertContains('Vie du cabinet', $this->rubrics($collaborator));
    }
}
