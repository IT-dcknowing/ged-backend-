<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Exercise;
use App\Models\Folder;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Lot 3.2 et Explorateur : dépôt guidé (type => dossier), nommage X4, contrôles Q-04,
 * visionneuse, téléchargement journalisé, déplacement.
 */
class DocumentDepositTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = $this->makeClient('CLI-0042', 'KANGA DISTRIBUTION');
        app(ExerciseService::class)->open($this->client, 2026, null);
    }

    private function makeClient(string $code, string $name): Client
    {
        $client = Client::create(['code' => $code, 'name' => $name, 'is_active' => true]);
        $client->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($client);

        return $client;
    }

    private function pdf(string $name = 'scan.pdf', string $body = 'facture'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% ".$body."\n%%EOF\n");
    }

    private function type(string $code): int
    {
        return DocumentType::query()->where('code', $code)->value('id');
    }

    private function folder(string $key, ?Client $client = null): Folder
    {
        return Folder::query()->where('client_id', ($client ?? $this->client)->id)->where('model_key', $key)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(array $extra = []): array
    {
        return $extra + [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => $this->type('FACT-ACH'),
            'exercise' => 2026,
            'document_date' => '2026-03-15',
            'tiers' => 'Orange CI',
            'label' => 'Abonnement fibre mars',
            'amount' => 45000,
            'files' => [$this->pdf()],
        ];
    }

    public function test_the_type_decides_the_folder_and_the_file_is_renamed(): void
    {
        $user = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);

        $response = $this->actingAs($user)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.0.name', '2026-03-15_CLI-0042_FACT-ACH_Orange-CI_Abonnement-fibre-mars.pdf')
            ->assertJsonPath('data.0.amount', 45000)
            ->assertJsonPath('data.0.file.previewable', true);

        $achats = $this->folder('ex/pc/ach');
        $this->assertSame($achats->id, $response->json('folder_id'));
        $this->assertStringStartsWith('CLI-0042/EX_2026/', $achats->path);

        $document = Document::query()->sole();
        Storage::disk('local')->assertExists($document->currentVersion->storage_path);
        $this->assertSame('scan.pdf', $document->currentVersion->original_name);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentDeposited->value)->count());
    }

    public function test_a_sub_folder_of_the_rubric_can_be_chosen_but_not_another_rubric(): void
    {
        $user = $this->makeUser(RoleName::GedManager);
        $banques = $this->folder('ex/pc/bq');
        $sgbci = app(FolderService::class)->create($banques, 'Compte SGBCI', $user);

        $this->actingAs($user)->post('/api/v1/documents', $this->payload([
            'document_type_id' => $this->type('REL-BQ'), 'folder_id' => $sgbci->id, 'tiers' => 'SGBCI', 'label' => 'Relevé mars',
        ]), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('folder_id', $sgbci->id);

        $this->actingAs($user)->post('/api/v1/documents', $this->payload([
            'folder_id' => $this->folder('ex/pc/vte')->id, 'files' => [$this->pdf('autre.pdf', 'autre')],
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['folder_id']);
    }

    public function test_unknown_documents_go_to_the_inbox(): void
    {
        $user = $this->makeUser(RoleName::GedManager);

        $this->actingAs($user)->post('/api/v1/documents', $this->payload([
            'document_type_id' => $this->type('NC'), 'tiers' => null, 'label' => null, 'files' => [$this->pdf('IMG-4471.pdf'), $this->pdf('photo.pdf', 'photo')],
        ]), ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(2, 'data');

        $this->assertSame(2, Document::query()->where('folder_id', $this->folder('inbox')->id)->count());
        $this->actingAs($user)->getJson('/api/v1/explorer/clients')->assertJsonPath('data.0.inbox_count', 2);
    }

    public function test_the_cabinet_space_uses_the_rubric_of_the_type_and_respects_restrictions(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);

        $this->actingAs($manager)->post('/api/v1/documents', [
            'space' => 'cabinet', 'document_type_id' => $this->type('MODELE'), 'document_date' => '2026-11-03',
            'label' => 'Lettre de mission type', 'files' => [$this->pdf('lm.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.0.name', '2026-11-03_CAB_MODELE_Divers_Lettre-de-mission-type.pdf');

        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $rh = Folder::query()->where('space', 'cabinet')->where('model_key', 'cab/rh')->sole();
        $this->actingAs($collaborator)->post('/api/v1/documents', [
            'space' => 'cabinet', 'document_type_id' => $this->type('RH-CAB'), 'folder_id' => $rh->id,
            'document_date' => '2026-11-03', 'files' => [$this->pdf('rh.pdf')],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['folder_id' => 'périmètre']);
    }

    public function test_files_are_checked_before_anything_is_stored(): void
    {
        $user = $this->makeUser(RoleName::GedManager);

        $this->actingAs($user)->post('/api/v1/documents', $this->payload(['files' => [UploadedFile::fake()->createWithContent('outil.exe', 'MZ')]]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'Format refusé']);
        $this->actingAs($user)->post('/api/v1/documents', $this->payload(['files' => [UploadedFile::fake()->createWithContent('faux.pdf', 'ceci est du texte')]]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'ne correspond pas']);

        $this->actingAs($user)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($user)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'déjà été déposé']);

        $this->assertSame(1, Document::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles('documents'));
    }

    public function test_a_closed_exercise_and_accounts_without_permission_are_refused(): void
    {
        Exercise::query()->sole()->forceFill(['statut' => 'cloture'])->save();
        Folder::query()->where('client_id', $this->client->id)->withinPath($this->folder('ex')->path)->update(['is_read_only' => true]);

        // Données préparées avant toute connexion (le compte de la plateforme ne voit aucun type).
        $payload = $this->payload();

        $this->actingAs($this->makeUser(RoleName::GedManager))->post('/api/v1/documents', $payload, ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['folder_id' => 'lecture seule']);
        $this->actingAs($this->makeUser(RoleName::Auditor))->post('/api/v1/documents', $payload, ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->post('/api/v1/documents', $payload, ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_preview_and_download_follow_the_folder_rights_and_are_logged(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $id = $this->actingAs($manager)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])->json('data.0.id');

        $this->actingAs($manager)->get("/api/v1/documents/{$id}/preview")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $download = $this->actingAs($manager)->get("/api/v1/documents/{$id}/download")->assertOk();
        $this->assertStringContainsString('2026-03-15_CLI-0042_FACT-ACH_Orange-CI_Abonnement-fibre-mars.pdf', (string) $download->headers->get('Content-Disposition'));

        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentViewed->value)->count());
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentDownloaded->value)->count());

        // Un compte hors périmètre ne voit ni la fiche ni le fichier.
        $outsider = $this->makeUser(RoleName::Collaborator, ['department_id' => Department::create(['code' => 'DEP-09', 'name' => 'Autre', 'is_active' => true])->id]);
        $this->actingAs($outsider)->getJson("/api/v1/documents/{$id}")->assertForbidden();
        $this->actingAs($outsider)->get("/api/v1/documents/{$id}/download")->assertForbidden();
    }

    public function test_a_document_moves_within_its_client_only(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $other = $this->makeClient('CLI-0057', 'BOULANGERIE');
        $id = $this->actingAs($manager)->post('/api/v1/documents', $this->payload(['document_type_id' => $this->type('NC')]), ['Accept' => 'application/json'])->json('data.0.id');

        $this->actingAs($manager)->postJson("/api/v1/documents/{$id}/move", ['destination_id' => $this->folder('ex/pc/ach')->id])
            ->assertOk()->assertJsonPath('data.folder_id', $this->folder('ex/pc/ach')->id);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentMoved->value)->count());

        $this->actingAs($manager)->postJson("/api/v1/documents/{$id}/move", ['destination_id' => $this->folder('inbox', $other)->id])
            ->assertUnprocessable();
        // Ni à la racine d'un exercice : seules les rubriques reçoivent des documents.
        $this->actingAs($manager)->postJson("/api/v1/documents/{$id}/move", ['destination_id' => $this->folder('ex')->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['folder_id' => 'rubrique']);
    }

    public function test_documents_are_listed_by_folder_and_searched(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $this->actingAs($manager)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])->assertCreated();

        $this->actingAs($manager)->getJson('/api/v1/explorer/documents?folder_id='.$this->folder('ex/pc/ach')->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.tiers', 'Orange CI');
        $this->actingAs($manager)->getJson("/api/v1/explorer/documents?space=client&client_id={$this->client->id}&q=orange")
            ->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($manager)->getJson("/api/v1/explorer/documents?space=client&client_id={$this->client->id}&q=inconnu")
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_searching_all_clients_only_returns_the_documents_of_the_accounts_perimeter(): void
    {
        // Explorateur en cartes (série 2, point 19.5) : à la racine de l'Espace Clients, la recherche
        // porte sur tous les clients, mais seulement ceux du département du compte.
        $fiscal = Department::create(['code' => 'DEP-02', 'name' => 'Fiscalité', 'is_active' => true]);
        $other = Client::create(['code' => 'CLI-0099', 'name' => 'AUTRE CLIENT', 'is_active' => true]);
        $other->departments()->attach($fiscal->id);
        app(FolderService::class)->createForClient($other);
        app(ExerciseService::class)->open($other, 2026, null);
        $manager = $this->makeUser(RoleName::GedManager);
        $this->actingAs($manager)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($manager)->post('/api/v1/documents', $this->payload(['client_id' => $other->id, 'files' => [$this->pdf('autre.pdf', 'autre')]]), ['Accept' => 'application/json'])->assertCreated();

        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $found = $this->actingAs($collaborator)->getJson('/api/v1/explorer/documents?space=client&q=orange')->assertOk()->json('data');
        $this->assertSame([$this->client->id], array_values(array_unique(array_column(array_column($found, 'client'), 'id'))));
        $this->assertCount(2, $this->actingAs($manager)->getJson('/api/v1/explorer/documents?space=client&q=orange')->assertOk()->json('data'));

        // Ni par l'identifiant du client, ni par l'ouverture directe de son dossier.
        $this->actingAs($collaborator)->getJson("/api/v1/explorer/documents?space=client&client_id={$other->id}&q=orange")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($collaborator)->getJson('/api/v1/explorer/documents?folder_id='.$this->folder('ex/pc/ach', $other)->id)->assertForbidden();
    }

    public function test_a_server_configuration_problem_returns_a_clear_503_without_storing_anything(): void
    {
        $user = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        // Production sans clés de chiffrement dans le .env : plus d'erreur 500 muette.
        config(['documents.keys' => '', 'documents.index_key' => '']);

        $this->actingAs($user)->post('/api/v1/documents', $this->payload(), ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVER_CONFIGURATION')
            ->assertJsonPath('message', "Une erreur est survenue lors de la sécurisation du document. Veuillez réessayer ou contacter l'administrateur si le problème persiste.");

        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('documents'));
    }
}
