<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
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
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;
use ZipArchive;

/**
 * Étape 2 (décisions B1 et B2 du 01/12/2026) : actions groupées de l'Explorateur. Chaque document
 * est contrôlé comme s'il était seul ; les refus sont listés avec leur motif sans bloquer les autres.
 */
class DocumentBulkActionsTest extends TestCase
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
        $this->client = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->client->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($this->client);
        app(ExerciseService::class)->open($this->client, 2026, null);
        $this->collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $this->ged = $this->makeUser(RoleName::GedManager);
    }

    private function folder(string $key): Folder
    {
        return Folder::query()->where('client_id', $this->client->id)->where('model_key', $key)->firstOrFail();
    }

    private function content(string $body): string
    {
        return "%PDF-1.4\n% {$body}\n".str_repeat("ligne {$body}\n", 30)."%%EOF\n";
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function deposit(string $body, string $type = 'FACT-ACH', array $extra = [], ?User $as = null): Document
    {
        $id = $this->actingAs($as ?? $this->collaborator)->post('/api/v1/documents', $extra + [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-15',
            'tiers' => 'Orange CI',
            'label' => 'Piece '.$body,
            'files' => [UploadedFile::fake()->createWithContent('f.pdf', $this->content($body))],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');

        return Document::query()->findOrFail($id);
    }

    public function test_bulk_trash_applies_the_rules_of_each_document(): void
    {
        $a = $this->deposit('a');
        $b = $this->deposit('b');
        $approved = $this->deposit('c');
        $approved->forceFill(['status' => Document::STATUS_APPROVED])->save();

        // Collaborateur : pas de documents.delete, rien n'est supprimé.
        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/trash', ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJsonCount(0, 'done')->assertJsonCount(2, 'skipped')
            ->assertJsonPath('skipped.0.reason', 'Droit de suppression insuffisant, ou document validé réservé au Responsable GED.');

        // Responsable GED sans motif : le document validé est ignoré, les autres partent.
        $this->actingAs($this->ged)->postJson('/api/v1/documents/bulk/trash', ['ids' => [$a->id, $b->id, $approved->id, 999999]])
            ->assertOk()
            ->assertJsonCount(2, 'done')
            ->assertJsonCount(2, 'skipped')
            ->assertJsonPath('message', '2 document(s) placé(s) dans la corbeille, 2 ignoré(s).')
            ->assertJsonFragment(['id' => $approved->id, 'name' => $approved->stored_name, 'reason' => 'Document validé : un motif de 10 caractères au moins est obligatoire.'])
            ->assertJsonFragment(['id' => 999999, 'name' => null, 'reason' => 'Document introuvable, dans la corbeille ou hors de votre périmètre.']);

        $this->assertNotNull(Document::withoutGlobalScope('not_deleted')->find($a->id)->deleted_at);
        $this->assertNull($approved->fresh()->deleted_at);

        $this->actingAs($this->ged)->postJson('/api/v1/documents/bulk/trash', ['ids' => [$approved->id], 'reason' => 'Doublon du relevé de mars'])
            ->assertOk()->assertJsonCount(1, 'done');

        $this->assertSame(3, AuditLog::query()->where('event', AuditEvent::DocumentDeleted)->count());
        $this->assertSame(3, AuditLog::query()->where('event', AuditEvent::DocumentsBulkAction)->count());
    }

    public function test_bulk_move_skips_what_cannot_move_and_renames_on_collision(): void
    {
        $destination = $this->folder('ex/pc/ach');
        $sub = $this->actingAs($this->ged)->postJson('/api/v1/folders', ['parent_id' => $destination->id, 'name' => 'Fournisseur Orange'])
            ->assertCreated()->json('data.id');

        $inPlace = $this->deposit('meme');
        $other = $this->deposit('meme-bis', 'FACT-ACH', ['folder_id' => $sub, 'label' => 'Piece meme']);
        $bank = $this->deposit('releve', 'REL-BQ');
        $this->assertSame($inPlace->stored_name, $other->stored_name);

        $response = $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/move', [
            'ids' => [$inPlace->id, $other->id, $bank->id],
            'destination_id' => $destination->id,
        ])->assertOk()->assertJsonCount(2, 'done')->assertJsonCount(1, 'skipped');

        $this->assertSame('Le document est déjà dans ce dossier.', $response->json('skipped.0.reason'));
        $moved = $other->fresh();
        $this->assertSame($destination->id, $moved->folder_id);
        $this->assertSame(pathinfo($inPlace->stored_name, PATHINFO_FILENAME).'-2.pdf', $moved->stored_name);
        $this->assertSame($destination->id, $bank->fresh()->folder_id);

        $log = AuditLog::query()->where('event', AuditEvent::DocumentMoved)->where('details->renamed_from', $inPlace->stored_name)->first();
        $this->assertNotNull($log);
    }

    public function test_bulk_submit_only_submits_own_drafts(): void
    {
        $mine = $this->deposit('brouillon', 'RAPP', ['submit' => '0']);
        $other = $this->deposit('autre', 'RAPP', ['submit' => '0'], $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]));
        $deposited = $this->deposit('simple');
        $this->assertSame(Document::STATUS_DRAFT, $mine->status);

        // Personne pour valider : la soumission est refusée, le brouillon reste brouillon.
        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/submit', ['ids' => [$mine->id]])
            ->assertOk()->assertJsonCount(0, 'done')
            ->assertJsonFragment(['id' => $mine->id, 'name' => $mine->stored_name, 'reason' => DocumentValidationService::NO_APPROVER]);
        $this->assertSame(Document::STATUS_DRAFT, $mine->fresh()->status);
        $this->makeUser(RoleName::Director);

        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/submit', ['ids' => [$mine->id, $other->id, $deposited->id]])
            ->assertOk()
            ->assertJsonCount(1, 'done')
            ->assertJsonFragment(['id' => $other->id, 'name' => $other->stored_name, 'reason' => 'Seul le déposant d\'un brouillon peut le soumettre.'])
            ->assertJsonFragment(['id' => $deposited->id, 'name' => $deposited->stored_name, 'reason' => 'Seul un brouillon peut être soumis à validation.']);

        $this->assertSame(Document::STATUS_PENDING, $mine->fresh()->status);
        $this->assertSame(Document::STATUS_DRAFT, $other->fresh()->status);
    }

    public function test_a_batch_is_limited_to_one_hundred_documents(): void
    {
        $this->actingAs($this->ged)->postJson('/api/v1/documents/bulk/trash', ['ids' => range(1, 101)])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids' => 'Cent documents au plus']);
        $this->actingAs($this->ged)->postJson('/api/v1/documents/bulk/submit', ['ids' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids']);
    }

    public function test_the_zip_contains_the_exact_files_in_their_folder_tree(): void
    {
        $a = $this->deposit('alpha');
        $b = $this->deposit('beta', 'REL-BQ');
        $outsider = $this->makeUser(RoleName::Collaborator, ['department_id' => Department::create(['code' => 'DEP-09', 'name' => 'Social', 'is_active' => true])->id]);

        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/zip-check', ['ids' => [$a->id, $b->id, 999999]])
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('total_bytes', strlen($this->content('alpha')) + strlen($this->content('beta')))
            ->assertJsonCount(1, 'skipped');

        $response = $this->actingAs($this->collaborator)->get('/api/v1/documents/bulk/zip?ids='.$a->id.','.$b->id)->assertOk();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $entries = $this->unzip($response->streamedContent());
        $this->assertCount(2, $entries);
        $pathA = collect(array_keys($entries))->first(fn ($p) => str_ends_with($p, $a->stored_name));
        $this->assertNotNull($pathA);
        $this->assertStringStartsWith('CLI-0042/', $pathA);
        $this->assertSame($this->content('alpha'), $entries[$pathA]);
        $this->assertContains($this->content('beta'), $entries);

        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentsZipDownloaded)->count());
        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::DocumentDownloaded)->count());

        // Hors périmètre : rien à télécharger.
        $this->actingAs($outsider)->getJson('/api/v1/documents/bulk/zip?ids='.$a->id)->assertUnprocessable();
    }

    public function test_an_altered_file_is_left_out_of_the_zip_and_logged(): void
    {
        $a = $this->deposit('sain');
        $b = $this->deposit('abime');
        $version = DocumentVersion::query()->findOrFail($b->current_version_id);
        $raw = Storage::disk('local')->get($version->storage_path);
        $raw[30] = chr(ord($raw[30]) ^ 0x01);
        Storage::disk('local')->put($version->storage_path, $raw);

        $entries = $this->unzip($this->actingAs($this->collaborator)->get('/api/v1/documents/bulk/zip?ids='.$a->id.','.$b->id)->assertOk()->streamedContent());

        $this->assertSame([$this->content('sain')], array_values($entries));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentIntegrityFailed)->count());
    }

    public function test_zip_limits_size_and_rate(): void
    {
        $a = $this->deposit('gros');
        DocumentVersion::query()->whereKey($a->current_version_id)->update(['size_bytes' => 1024 * 1024 * 1024 + 1]);

        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/zip-check', ['ids' => [$a->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids' => 'dépasse 1 Go']);

        $b = $this->deposit('petit');
        RateLimiter::increment('document-zip|'.$this->collaborator->id, 60, 120);
        $this->actingAs($this->collaborator)->getJson('/api/v1/documents/bulk/zip?ids='.$b->id)->assertStatus(429);
    }

    /**
     * @return array<string, string>
     */
    private function unzip(string $binary): array
    {
        $file = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($file, $binary);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true, 'Archive ZIP invalide.');
        $entries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($file);

        return $entries;
    }
}
