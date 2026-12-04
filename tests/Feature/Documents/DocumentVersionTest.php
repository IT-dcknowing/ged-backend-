<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Lot 3.3 : nouvelle version depuis la fiche (RG-09, INC-07), historique et téléchargement
 * des anciennes versions. Droit documents.edit, note obligatoire, changement de format accepté.
 */
class DocumentVersionTest extends TestCase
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
        $this->client = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->client->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($this->client);
        app(ExerciseService::class)->open($this->client, 2026, null);
    }

    private function pdf(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('releve.pdf', "%PDF-1.4\n% {$body}\n%%EOF\n");
    }

    private function deposit($user, string $body = 'version 1'): int
    {
        return $this->actingAs($user)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', 'REL-BQ')->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-31',
            'tiers' => 'SGBCI',
            'label' => 'Relevé mars',
            'files' => [$this->pdf($body)],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
    }

    private function addVersion($user, int $id, UploadedFile $file, string $note = 'Correction du solde final')
    {
        return $this->actingAs($user)->post("/api/v1/documents/{$id}/versions", ['file' => $file, 'note' => $note], ['Accept' => 'application/json']);
    }

    public function test_a_new_version_keeps_the_previous_one_and_the_document_card(): void
    {
        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $id = $this->deposit($collaborator);
        $first = Document::query()->find($id)->currentVersion;

        $this->addVersion($collaborator, $id, $this->pdf('version 2'))->assertCreated()
            ->assertJsonPath('message', 'Version 2 enregistrée.')
            ->assertJsonPath('data.versions_count', 2)
            ->assertJsonPath('data.name', '2026-03-31_CLI-0042_REL-BQ_SGBCI_Releve-mars.pdf')
            ->assertJsonPath('data.tiers', 'SGBCI')
            ->assertJsonPath('data.status', 'depose');

        $document = Document::query()->find($id);
        $this->assertNotSame($first->id, $document->current_version_id);
        Storage::disk('local')->assertExists($first->storage_path);
        Storage::disk('local')->assertExists($document->currentVersion->storage_path);

        $versions = $this->actingAs($collaborator)->getJson("/api/v1/documents/{$id}/versions")->assertOk()->json('data');
        $this->assertSame([2, 1], array_column($versions, 'number'));
        $this->assertSame([true, false], array_column($versions, 'current'));
        $this->assertSame('Correction du solde final', $versions[0]['note']);
        $this->assertNull($versions[1]['note']);
        $this->assertSame($collaborator->name, $versions[0]['uploader']);

        $log = AuditLog::query()->where('event', AuditEvent::DocumentVersionAdded->value)->sole();
        $this->assertSame(2, $log->details['version']);
        $this->assertSame('Correction du solde final', $log->details['note']);
    }

    public function test_the_note_is_required_and_an_identical_file_is_refused(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $id = $this->deposit($manager);

        $this->addVersion($manager, $id, $this->pdf('version 2'), '')->assertUnprocessable()->assertJsonValidationErrors(['note']);
        $this->addVersion($manager, $id, $this->pdf('version 2'), 'abc')->assertUnprocessable()->assertJsonValidationErrors(['note' => '5 caractères']);
        $this->actingAs($manager)->post("/api/v1/documents/{$id}/versions", ['note' => 'Sans fichier joint'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->addVersion($manager, $id, $this->pdf('version 1'))->assertUnprocessable()->assertJsonValidationErrors(['file' => 'identique']);
        $this->addVersion($manager, $id, UploadedFile::fake()->createWithContent('outil.js', 'alert(1);'))
            ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'Format refusé']);

        $this->assertSame(1, Document::query()->find($id)->versions_count);
    }

    public function test_another_format_is_accepted_and_the_name_takes_the_new_extension(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $id = $this->deposit($manager);

        $this->addVersion($manager, $id, UploadedFile::fake()->createWithContent('releve.csv', "date;montant\n2026-03-31;1500000\n"))
            ->assertCreated()
            ->assertJsonPath('data.name', '2026-03-31_CLI-0042_REL-BQ_SGBCI_Releve-mars.csv')
            ->assertJsonPath('data.file.extension', 'csv');
    }

    public function test_an_old_version_is_downloaded_with_its_number_and_the_download_is_logged(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $id = $this->deposit($manager);
        $this->addVersion($manager, $id, $this->pdf('version 2'))->assertCreated();
        $versions = $this->actingAs($manager)->getJson("/api/v1/documents/{$id}/versions")->json('data');

        $old = $this->actingAs($manager)->get("/api/v1/documents/{$id}/versions/{$versions[1]['id']}/download")->assertOk();
        $this->assertStringContainsString('Releve-mars_v1.pdf', (string) $old->headers->get('Content-Disposition'));
        $this->assertStringContainsString('version 1', $old->streamedContent());

        $current = $this->actingAs($manager)->get("/api/v1/documents/{$id}/versions/{$versions[0]['id']}/download")->assertOk();
        $this->assertStringContainsString('Releve-mars.pdf', (string) $current->headers->get('Content-Disposition'));

        $log = AuditLog::query()->where('event', AuditEvent::DocumentDownloaded->value)->orderBy('id')->first();
        $this->assertSame(1, $log->details['version']);

        // Une version d'un autre document n'est pas accessible par cette adresse.
        $other = $this->deposit($manager, 'autre document');
        $otherVersion = Document::query()->find($other)->current_version_id;
        $this->actingAs($manager)->get("/api/v1/documents/{$id}/versions/{$otherVersion}/download")->assertNotFound();
    }

    public function test_the_permission_and_the_closed_exercise_are_enforced(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $id = $this->deposit($manager);
        $intern = $this->makeUser(RoleName::Intern);
        $auditor = $this->makeUser(RoleName::Auditor);

        $this->addVersion($intern, $id, $this->pdf('version 2'))->assertForbidden();
        $this->addVersion($auditor, $id, $this->pdf('version 2'))->assertForbidden();
        $this->actingAs($manager)->getJson("/api/v1/documents/{$id}")->assertJsonPath('data.can.add_version', true);

        Folder::query()->where('client_id', $this->client->id)->update(['is_read_only' => true]);
        $this->addVersion($manager, $id, $this->pdf('version 2'))
            ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'exercice clôturé']);

        // Document à la corbeille : plus de nouvelle version.
        Folder::query()->where('client_id', $this->client->id)->update(['is_read_only' => false]);
        $this->actingAs($manager)->deleteJson("/api/v1/documents/{$id}")->assertOk();
        $this->addVersion($manager, $id, $this->pdf('version 2'))->assertNotFound();
    }
}
