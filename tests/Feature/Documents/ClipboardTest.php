<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\DocumentValidationService;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Copier, couper, coller dans l'Explorateur (08/12/2026) : même espace uniquement ; une copie est un
 * nouveau dépôt (version courante re-chiffrée, circuit de validation) ; un dossier ajouté se copie
 * avec son contenu ; couper puis coller = déplacer, avec les règles du déplacement.
 */
class ClipboardTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Client $client;

    private User $collaborator;

    private User $ged;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = $this->makeClient('CLI-0042', 'KANGA DISTRIBUTION');
        $this->collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $this->ged = $this->makeUser(RoleName::GedManager);
    }

    private function makeClient(string $code, string $name): Client
    {
        $client = Client::create(['code' => $code, 'name' => $name, 'is_active' => true]);
        $client->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($client);
        app(ExerciseService::class)->open($client, 2026, null);

        return $client;
    }

    private function folder(string $key, ?Client $client = null): Folder
    {
        return Folder::query()->where('client_id', ($client ?? $this->client)->id)->where('model_key', $key)->firstOrFail();
    }

    private function content(string $body): string
    {
        return "%PDF-1.4\n% {$body}\n".str_repeat("ligne {$body}\n", 30)."%%EOF\n";
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function deposit(string $body, array $extra = [], ?Client $client = null): Document
    {
        $id = $this->actingAs($this->collaborator)->post('/api/v1/documents', $extra + [
            'space' => 'client',
            'client_id' => ($client ?? $this->client)->id,
            'document_type_id' => DocumentType::query()->where('code', 'FACT-ACH')->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-15',
            'tiers' => 'Orange CI',
            'label' => 'Piece '.$body,
            'amount' => 125000,
            'files' => [UploadedFile::fake()->createWithContent('f.pdf', $this->content($body))],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');

        return Document::query()->findOrFail($id);
    }

    private function subfolder(Folder $parent, string $name): Folder
    {
        $id = $this->actingAs($this->ged)->postJson('/api/v1/folders', ['parent_id' => $parent->id, 'name' => $name])->assertCreated()->json('data.id');

        return Folder::query()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function paste(User $user, array $payload)
    {
        return $this->actingAs($user)->postJson('/api/v1/clipboard/paste', $payload);
    }

    public function test_a_copied_document_is_a_new_deposit_with_the_current_version_re_encrypted(): void
    {
        $original = $this->deposit('a');
        $original->forceFill(['status' => Document::STATUS_APPROVED, 'validator_id' => $this->ged->id])->save();
        $destination = $this->subfolder($this->folder('ex/pc/ach'), 'Fournisseur Orange');

        $this->paste($this->collaborator, ['mode' => 'copy', 'documents' => [$original->id], 'destination_id' => $destination->id])
            ->assertOk()
            ->assertJsonCount(1, 'done')
            ->assertJsonCount(0, 'skipped')
            ->assertJsonPath('done.0.type', 'document')
            ->assertJsonPath('message', '1 élément(s) copié(s).');

        $copy = Document::query()->where('folder_id', $destination->id)->sole();
        $source = $original->fresh();
        $this->assertNotSame($source->id, $copy->id);
        $this->assertSame($source->folder_id, $this->folder('ex/pc/ach')->id);
        $this->assertSame([$source->stored_name, $source->label, $source->tiers, $source->amount, $source->document_type_id, $source->document_date->toDateString()],
            [$copy->stored_name, $copy->label, $copy->tiers, $copy->amount, $copy->document_type_id, $copy->document_date->toDateString()]);
        // Nouveau dépôt : le copieur est le déposant, et la copie d'un document validé repasse par le circuit.
        $this->assertSame($this->collaborator->id, $copy->depositor_id);
        $this->assertSame(DocumentValidationService::initialStatus($copy->type, true), $copy->status);
        $this->assertNotSame(Document::STATUS_APPROVED, $copy->status);
        $this->assertNull($copy->validator_id);
        $this->assertSame(1, $copy->versions_count);

        $sourceVersion = $source->currentVersion;
        $copyVersion = $copy->currentVersion;
        $this->assertNotSame($sourceVersion->storage_path, $copyVersion->storage_path);
        $this->assertNotSame($sourceVersion->wrapped_key, $copyVersion->wrapped_key);
        $this->assertSame($sourceVersion->content_hmac, $copyVersion->content_hmac);
        $this->assertSame('Copie de '.$source->stored_name, $copyVersion->note);
        $this->assertStringNotContainsString('ligne a', Storage::disk('local')->get($copyVersion->storage_path));

        $download = $this->actingAs($this->collaborator)->get("/api/v1/documents/{$copy->id}/download")->assertOk();
        $this->assertSame($this->content('a'), $download->streamedContent());

        $log = AuditLog::query()->where('event', AuditEvent::DocumentCopied->value)->sole();
        $this->assertSame($source->id, $log->details['source']['id']);
        $this->assertSame($copy->id, $log->details['document']['id']);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentsBulkAction->value)->where('details->action', 'paste_copy')->count());
    }

    public function test_a_copy_is_refused_in_its_own_folder_in_another_client_and_without_the_deposit_right(): void
    {
        $original = $this->deposit('a');
        $other = $this->makeClient('CLI-0050', 'SOTRA');

        $this->paste($this->collaborator, ['mode' => 'copy', 'documents' => [$original->id], 'destination_id' => $original->folder_id])
            ->assertOk()->assertJsonCount(0, 'done')
            ->assertJsonPath('skipped.0.reason', 'Ce document est déjà présent dans le dossier de destination.');

        $this->paste($this->collaborator, ['mode' => 'copy', 'documents' => [$original->id], 'destination_id' => $this->folder('ex/pc/ach', $other)->id])
            ->assertOk()->assertJsonCount(0, 'done')
            ->assertJsonPath('skipped.0.reason', "La copie reste dans le même dossier client ou dans l'Espace Cabinet.");

        // Directeur : voit tout mais ne dépose pas, donc ne copie pas.
        $director = $this->makeUser(RoleName::Director);
        $this->paste($director, ['mode' => 'copy', 'documents' => [$original->id], 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertOk()->assertJsonCount(0, 'done')
            ->assertJsonPath('skipped.0.reason', 'Droit insuffisant pour copier ce document (dépôt de documents).');

        // Auditeur : le dossier de destination n'est pas dans son périmètre.
        $this->paste($this->makeUser(RoleName::Auditor), ['mode' => 'copy', 'documents' => [$original->id], 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['destination_id']);

        $this->assertSame(1, Document::query()->count());
        $this->assertSame(1, DocumentVersion::query()->count());
    }

    private function rubric(string $key): Folder
    {
        return Folder::query()->where('space', 'cabinet')->where('model_key', 'cab/'.$key)->sole();
    }

    private function cabinetDeposit(Folder $folder, string $label): int
    {
        return $this->actingAs($this->ged)->post('/api/v1/documents', [
            'space' => 'cabinet',
            'document_type_id' => DocumentType::query()->where('code', 'FIN')->value('id'),
            'folder_id' => $folder->id,
            'document_date' => '2026-11-03',
            'label' => $label,
            'files' => [UploadedFile::fake()->createWithContent('n.pdf', $this->content($label))],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
    }

    public function test_a_folder_is_copied_with_its_subfolders_and_documents_and_renamed_like_windows(): void
    {
        $finance = $this->rubric('fin');
        $orange = $this->subfolder($finance, 'Fournisseur Orange');
        $q1 = $this->subfolder($orange, 'T1');
        $this->cabinetDeposit($orange, 'Contrat');
        $this->cabinetDeposit($q1, 'Facture janvier');

        // Collé dans son propre dossier parent : « Fournisseur Orange - Copie ».
        $this->paste($this->ged, ['mode' => 'copy', 'folders' => [$orange->id], 'destination_id' => $finance->id])
            ->assertOk()->assertJsonCount(1, 'done')->assertJsonCount(0, 'skipped')
            ->assertJsonPath('done.0.type', 'folder')
            ->assertJsonPath('done.0.name', 'Fournisseur Orange - Copie');

        $copy = Folder::query()->where('parent_id', $finance->id)->where('name', 'Fournisseur Orange - Copie')->sole();
        $copyQ1 = Folder::query()->where('parent_id', $copy->id)->where('name', 'T1')->sole();
        $this->assertSame($finance->path.'/Fournisseur Orange - Copie/T1', $copyQ1->path);
        $this->assertSame('free', $copyQ1->kind->value);
        $this->assertSame($finance->access_level, $copyQ1->access_level);
        $this->assertSame(1, Document::query()->where('folder_id', $copy->id)->count());
        $this->assertSame(1, Document::query()->where('folder_id', $copyQ1->id)->count());
        $this->assertSame(4, Document::query()->count());

        // Une deuxième fois : « Fournisseur Orange - Copie (2) ».
        $this->paste($this->ged, ['mode' => 'copy', 'folders' => [$orange->id], 'destination_id' => $finance->id])
            ->assertOk()->assertJsonPath('done.0.name', 'Fournisseur Orange - Copie (2)');

        $logs = AuditLog::query()->where('event', AuditEvent::FolderCopied->value)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame($orange->id, $logs[0]->details['source']['id']);
        $this->assertSame(2, $logs[0]->details['folders']);
        $this->assertSame(4, AuditLog::query()->where('event', AuditEvent::DocumentCopied->value)->count());
    }

    public function test_a_folder_is_not_copied_into_itself_nor_a_model_folder(): void
    {
        $finance = $this->rubric('fin');
        $orange = $this->subfolder($finance, 'Fournisseur Orange');
        $q1 = $this->subfolder($orange, 'T1');

        $this->paste($this->ged, ['mode' => 'copy', 'folders' => [$orange->id], 'destination_id' => $q1->id])
            ->assertOk()->assertJsonPath('skipped.0.reason', 'Un dossier ne se copie pas dans lui-même.');

        $this->paste($this->ged, ['mode' => 'copy', 'folders' => [$this->folder('ex/pc/ach')->id], 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertOk()->assertJsonPath('skipped.0.reason', 'Seul un dossier ajouté se copie.');

        $this->assertSame(0, Folder::query()->where('name', 'like', '%Copie%')->count());
    }

    public function test_cut_then_paste_moves_documents_and_folders_with_the_move_rules(): void
    {
        $purchases = $this->folder('ex/pc/ach');
        $sales = $this->folder('ex/pc/vte');
        $orange = $this->subfolder($purchases, 'Fournisseur Orange');
        $a = $this->deposit('a');
        $approved = $this->deposit('b');
        $approved->forceFill(['status' => Document::STATUS_APPROVED, 'validator_id' => $this->ged->id])->save();

        // Document validé : motif commun demandé avant de déplacer quoi que ce soit.
        $this->paste($this->ged, ['mode' => 'cut', 'documents' => [$a->id, $approved->id], 'folders' => [$orange->id], 'destination_id' => $sales->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->assertSame($purchases->id, $a->fresh()->folder_id);
        $this->assertSame($purchases->id, $orange->fresh()->parent_id);

        $this->paste($this->ged, ['mode' => 'cut', 'documents' => [$a->id, $approved->id], 'folders' => [$orange->id], 'destination_id' => $sales->id, 'reason' => 'Erreur de classement'])
            ->assertOk()->assertJsonCount(3, 'done')->assertJsonPath('message', '3 élément(s) déplacé(s).');

        $this->assertSame($sales->id, $a->fresh()->folder_id);
        $this->assertSame($sales->id, $approved->fresh()->folder_id);
        $this->assertSame($sales->id, $orange->fresh()->parent_id);
        $this->assertSame(2, Document::query()->count());
        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::DocumentMoved->value)->count());
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::FolderMoved->value)->count());

        // Collaborateur : pas le droit de gérer les dossiers, le dossier est ignoré.
        $this->paste($this->collaborator, ['mode' => 'cut', 'folders' => [$orange->id], 'destination_id' => $purchases->id])
            ->assertOk()->assertJsonCount(0, 'done')->assertJsonPath('skipped.0.reason', 'Droit insuffisant pour déplacer ce dossier.');
    }

    public function test_copying_into_a_rubric_open_to_all_requires_a_confirmation(): void
    {
        $id = $this->cabinetDeposit($this->rubric('fin'), 'Tarifs 2026');

        $this->paste($this->ged, ['mode' => 'copy', 'documents' => [$id], 'destination_id' => $this->rubric('shr')->id])
            ->assertStatus(409)->assertJsonPath('code', 'SHARE_CONFIRMATION_REQUIRED');
        $this->assertSame(1, Document::query()->count());

        $this->paste($this->ged, ['mode' => 'copy', 'documents' => [$id], 'destination_id' => $this->rubric('shr')->id, 'confirm_share' => true])
            ->assertOk()->assertJsonCount(1, 'done');
        $this->assertTrue(AuditLog::query()->where('event', AuditEvent::DocumentCopied->value)->sole()->details['shared_with_all']);
    }

    public function test_the_storage_quota_and_the_limits_block_the_whole_paste(): void
    {
        $original = $this->deposit('a');
        Company::query()->whereKey($this->defaultCompanyId())->update(['storage_quota_gb' => 1]);
        $original->currentVersion->forceFill(['size_bytes' => 1024 * 1024 * 1024 - 10])->save();

        $this->paste($this->collaborator, ['mode' => 'copy', 'documents' => [$original->id], 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['items' => 'Quota de stockage atteint']);
        $this->assertSame(1, Document::query()->count());

        $this->paste($this->collaborator, ['mode' => 'copy', 'documents' => range(1, 101), 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['documents']);
        $this->paste($this->collaborator, ['mode' => 'copy', 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['items']);
        $this->paste($this->collaborator, ['mode' => 'move', 'documents' => [$original->id], 'destination_id' => $this->folder('ex/pc/vte')->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['mode']);
    }

    public function test_the_explorer_tells_what_can_be_copied(): void
    {
        $document = $this->deposit('a');
        $orange = $this->subfolder($this->folder('ex/pc/ach'), 'Fournisseur Orange');

        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}")->assertOk()->assertJsonPath('data.can.copy', true);

        $folders = collect($this->actingAs($this->ged)->getJson("/api/v1/explorer/tree?space=client&client_id={$this->client->id}")->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($folders[$orange->id]['can']['copy']);
        $this->assertFalse($folders[$this->folder('ex/pc/ach')->id]['can']['copy']);
    }
}
