<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Partage nominatif (08/12/2026, série 2, point 6.1) : destinataires de l'organisation, consultation
 * seule, distinct de la validation, contrôlé côté serveur.
 */
class DocumentShareTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private User $ged;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->ged = $this->makeUser(RoleName::GedManager, ['name' => 'Responsable GED']);
        $this->colleague = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id, 'name' => 'Yann Gomis']);
    }

    private function deposit(array $extra = [], string $type = 'FIN', string $label = 'Budget 2027'): TestResponse
    {
        return $this->actingAs($this->ged)->post('/api/v1/documents', [
            'space' => 'cabinet',
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'document_date' => '2026-11-03',
            'label' => $label,
            'files' => [UploadedFile::fake()->createWithContent(uniqid().'.pdf', "%PDF-1.4\n% {$label} ".uniqid()."\n%%EOF\n")],
        ] + $extra, ['Accept' => 'application/json']);
    }

    public function test_recipients_are_the_active_members_of_the_organisation_with_their_department(): void
    {
        $this->makeUser(RoleName::Collaborator, ['name' => 'Compte inactif', 'is_active' => false]);
        $other = Company::create(['name' => 'Autre organisation', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
        $stranger = $this->makeUser(RoleName::Collaborator, ['company_id' => $other->id, 'name' => 'Externe']);

        $list = collect($this->actingAs($this->ged)->getJson('/api/v1/documents/share-recipients')->assertOk()->json('data'));
        $this->assertSame(['name' => 'Yann Gomis', 'department' => 'Comptabilité', 'role' => 'Collaborateur'], collect($list->firstWhere('name', 'Yann Gomis'))->only(['name', 'department', 'role'])->all());
        $this->assertNull($list->firstWhere('name', 'Compte inactif'));
        $this->assertNull($list->firstWhere('name', 'Externe'));
        $this->assertNull($list->firstWhere('name', 'Responsable GED'));

        // Destinataire d'une autre organisation : refusé.
        $this->deposit(['share_with' => [$stranger->id]])->assertUnprocessable()->assertJsonValidationErrors(['share_with.0']);
        $this->actingAs($this->makeUser(RoleName::Auditor))->getJson('/api/v1/documents/share-recipients')->assertForbidden();
    }

    public function test_a_shared_document_is_readable_by_its_recipient_only_and_nothing_more(): void
    {
        $id = $this->deposit(['share_with' => [$this->colleague->id]])->assertCreated()->json('data.0.id');
        $outsider = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);

        // Consultation : fiche, aperçu, téléchargement, recherche, « Partagés avec moi ».
        $this->actingAs($this->colleague)->getJson("/api/v1/documents/{$id}")->assertOk()
            ->assertJsonPath('data.can.move', false)->assertJsonPath('data.can.delete', false)->assertJsonPath('data.can.validate', false)
            ->assertJsonPath('data.can.share', false);
        $this->actingAs($this->ged)->getJson("/api/v1/documents/{$id}")->assertJsonPath('data.can.share', true);
        $this->actingAs($this->ged)->getJson("/api/v1/documents/{$id}/shares")->assertOk()
            ->assertJsonPath('data.0.name', 'Yann Gomis')->assertJsonPath('data.0.shared_by', 'Responsable GED');
        $this->actingAs($this->colleague)->get("/api/v1/documents/{$id}/preview")->assertOk();
        $this->actingAs($this->colleague)->get("/api/v1/documents/{$id}/download")->assertOk();
        $found = $this->actingAs($this->colleague)->getJson('/api/v1/search?q=Budget')->assertOk()->json('documents.0');
        $this->assertTrue($found['shared']);
        $this->assertNull($found['folder_path']);
        $mine = $this->actingAs($this->colleague)->getJson('/api/v1/documents/shared')->assertOk();
        $mine->assertJsonPath('data.0.document.id', $id)->assertJsonPath('data.0.shared_by', 'Responsable GED');
        $this->assertTrue(UserNotification::query()->where('user_id', $this->colleague->id)->where('kind', 'document.shared')->exists());

        // Rien d'autre : ni le dossier, ni les actions, ni un nouveau partage.
        $finance = Folder::query()->where('model_key', 'cab/fin')->sole();
        $this->actingAs($this->colleague)->getJson("/api/v1/explorer/documents?folder_id={$finance->id}")->assertForbidden();
        $this->actingAs($this->colleague)->patchJson("/api/v1/documents/{$id}", ['label' => 'Modifié'])->assertForbidden();
        $this->actingAs($this->colleague)->postJson("/api/v1/documents/{$id}/shares", ['user_ids' => [$outsider->id]])->assertForbidden();
        $this->actingAs($this->colleague)->postJson('/api/v1/documents/bulk/trash', ['ids' => [$id]]);
        $this->actingAs($this->colleague)->getJson("/api/v1/documents/{$id}")->assertOk()->assertJsonPath('data.id', $id);

        // Les autres membres n'y ont pas accès.
        $this->actingAs($outsider)->getJson("/api/v1/documents/{$id}")->assertForbidden();
        $this->assertSame([], $this->actingAs($outsider)->getJson('/api/v1/search?q=Budget')->json('documents'));

        // Retrait du partage : l'accès disparaît, journalisé.
        $this->actingAs($this->ged)->deleteJson("/api/v1/documents/{$id}/shares/{$this->colleague->id}")->assertOk();
        $this->actingAs($this->colleague)->getJson("/api/v1/documents/{$id}")->assertForbidden();
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentShared->value)->count());
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentShareRevoked->value)->count());

        // Partage depuis la fiche d'un document déjà déposé.
        $this->actingAs($this->ged)->postJson("/api/v1/documents/{$id}/shares", ['user_ids' => [$this->colleague->id]])->assertOk()
            ->assertJsonPath('message', 'Document partagé avec 1 collaborateur(s), en consultation.');
        $this->actingAs($this->colleague)->getJson("/api/v1/documents/{$id}")->assertOk();
    }

    public function test_sharing_does_not_submit_nor_bypass_the_validation_circuit(): void
    {
        DocumentType::query()->where('code', 'FIN')->update(['requires_validation' => true]);
        $director = $this->makeUser(RoleName::Director);
        $manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->compta->id]);

        // Brouillon partagé avec un responsable : il le consulte mais ne peut ni le soumettre ni le valider.
        $draft = $this->deposit(['submit' => '0', 'share_with' => [$manager->id]])->assertCreated()->json('data.0.id');
        $this->actingAs($manager)->getJson("/api/v1/documents/{$draft}")->assertOk()->assertJsonPath('data.status', 'brouillon');
        $this->actingAs($manager)->postJson("/api/v1/documents/{$draft}/submit")->assertForbidden();

        // Soumis et partagé : la validation reste celle du circuit (la Direction), pas le destinataire.
        $pending = $this->deposit(['share_with' => [$manager->id]], label: 'Budget soumis')->assertCreated()->json('data.0.id');
        $this->actingAs($manager)->postJson("/api/v1/documents/{$pending}/approve")->assertForbidden();
        $this->assertSame(0, $this->actingAs($manager)->getJson('/api/v1/validations/summary')->json('count'));
        $this->actingAs($director)->postJson("/api/v1/documents/{$pending}/approve")->assertOk()->assertJsonPath('data.status', 'valide');
    }

    public function test_the_deposit_types_show_the_validation_circuit(): void
    {
        DocumentType::query()->where('code', 'FIN')->update(['requires_validation' => true]);
        $types = collect($this->actingAs($this->ged)->getJson('/api/v1/explorer/types')->assertOk()->json('data'))->keyBy('code');

        $this->assertSame(['name' => 'Validation standard', 'steps' => ['Validation']], $types['FIN']['circuit']);
        $this->assertNull($types['MODELE']['circuit']);
    }
}
