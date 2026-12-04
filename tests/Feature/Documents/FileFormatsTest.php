<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\DocumentType;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\Support\OfficeFiles;
use Tests\TestCase;

/**
 * Formats de fichiers (04/12/2026) : ZIP, XLSM, 7Z et HTML acceptés par défaut, contenu réel
 * contrôlé, contenus actifs jamais affichés, réglage propre à chaque organisation.
 */
class FileFormatsTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->client->departments()->attach($compta->id);
        app(FolderService::class)->createForClient($this->client);
        app(ExerciseService::class)->open($this->client, 2026, null);
    }

    private function deposit($user, UploadedFile $file)
    {
        return $this->actingAs($user)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', 'FACT-ACH')->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-15',
            'label' => 'Pièce jointe',
            'files' => [$file],
        ], ['Accept' => 'application/json']);
    }

    public function test_archives_macro_workbooks_and_html_are_accepted_by_default(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);

        $files = [
            'zip' => UploadedFile::fake()->createWithContent('pieces.zip', OfficeFiles::zip(['a.txt' => 'facture 1', 'b.txt' => 'facture 2'])),
            '7z' => UploadedFile::fake()->createWithContent('archive.7z', "7z\xBC\xAF\x27\x1C\x00\x04".random_bytes(64)),
            'xlsm' => UploadedFile::fake()->createWithContent('calcul.xlsm', OfficeFiles::make('xl/', 'calcul', ['xl/vbaProject.bin' => 'macro'])),
            'html' => UploadedFile::fake()->createWithContent('page.html', '<!DOCTYPE html><html><body><script>alert(document.cookie)</script></body></html>'),
        ];

        foreach ($files as $extension => $file) {
            $this->deposit($manager, $file)->assertCreated()
                ->assertJsonPath('data.0.file.extension', $extension);
        }
    }

    public function test_the_real_content_is_checked_not_only_the_extension(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);

        // Une archive quelconque renommée en .docx n'est pas un document Word.
        $this->deposit($manager, UploadedFile::fake()->createWithContent('faux.docx', OfficeFiles::zip(['notes.txt' => 'texte'])))
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'ne correspond pas']);
        // Un PDF renommé en .zip non plus.
        $this->deposit($manager, UploadedFile::fake()->createWithContent('faux.zip', "%PDF-1.4\n%%EOF\n"))
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'ne correspond pas']);
        // Un classeur avec macros déguisé en .xlsx est refusé avec la bonne explication.
        $this->deposit($manager, UploadedFile::fake()->createWithContent('cache.xlsx', OfficeFiles::make('xl/', 'calcul', ['xl/vbaProject.bin' => 'macro'])))
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'XLSM']);
        // Programmes et scripts : toujours refusés.
        $this->deposit($manager, UploadedFile::fake()->createWithContent('outil.exe', 'MZ'))
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'Format refusé']);
        // Un vrai document Word passe.
        $this->deposit($manager, UploadedFile::fake()->createWithContent('lettre.docx', OfficeFiles::docx('lettre')))->assertCreated();
    }

    public function test_active_content_is_never_displayed_and_is_downloaded_as_a_binary_file(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $html = '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>';
        $id = $this->deposit($manager, UploadedFile::fake()->createWithContent('page.html', $html))->assertCreated()
            ->assertJsonPath('data.0.file.previewable', false)
            ->json('data.0.id');

        $this->actingAs($manager)->getJson("/api/v1/documents/{$id}/preview")->assertStatus(422)->assertJsonPath('code', 'PREVIEW_UNAVAILABLE');

        $download = $this->actingAs($manager)->get("/api/v1/documents/{$id}/download")->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.html', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', (string) $download->headers->get('Content-Security-Policy'));
        // Déchiffré côté serveur, identique à l'original.
        $this->assertSame($html, $download->streamedContent());
    }

    public function test_an_archive_is_downloaded_decrypted_with_its_name_and_extension(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $archive = OfficeFiles::zip(['releve.csv' => str_repeat("date;montant\n2026-03-01;1000\n", 2000)]);
        $id = $this->deposit($manager, UploadedFile::fake()->createWithContent('pieces.zip', $archive))->assertCreated()->json('data.0.id');

        $download = $this->actingAs($manager)->get("/api/v1/documents/{$id}/download")->assertOk()
            ->assertHeader('Content-Type', 'application/zip');
        $this->assertSame($archive, $download->streamedContent());
        $this->assertMatchesRegularExpression('/filename="?[^";]+\.zip"?/', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentDownloaded->value)->count());

        // Hors périmètre : refusé.
        $outsider = $this->makeUser(RoleName::Collaborator, ['department_id' => Department::create(['code' => 'DEP-09', 'name' => 'Autre', 'is_active' => true])->id]);
        $this->actingAs($outsider)->get("/api/v1/documents/{$id}/download")->assertForbidden();
    }

    public function test_each_organisation_chooses_its_formats_within_the_catalogue(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);

        // Jamais un programme, jamais un format inconnu, jamais une liste vide.
        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['deposit.formats' => ['pdf', 'exe']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['deposit.formats' => 'toujours refusé']);
        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['deposit.formats' => ['pdf', 'abc']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['deposit.formats' => 'inconnu']);
        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['deposit.formats' => []]])
            ->assertUnprocessable()->assertJsonValidationErrors(['deposit.formats']);
        // Un collaborateur ne règle rien.
        $this->actingAs($this->makeUser(RoleName::Collaborator))->patchJson('/api/v1/settings', ['settings' => ['deposit.formats' => ['pdf']]])->assertForbidden();

        // ZIP retiré, RAR ajouté : appliqué au dépôt et journalisé.
        $saved = $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['deposit.formats' => ['RAR', '.pdf', 'docx']]])
            ->assertOk()->json('settings');
        $this->assertSame(['pdf', 'docx', 'rar'], $saved['deposit.formats']);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::SettingsUpdated->value)->count());

        $this->deposit($ged, UploadedFile::fake()->createWithContent('pieces.zip', OfficeFiles::zip(['a.txt' => 'x'])))
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'Formats acceptés : PDF, DOCX, RAR']);

        $settings = $this->actingAs($ged)->getJson('/api/v1/settings')->assertOk()->json('deposit.formats');
        $this->assertFalse(collect($settings)->firstWhere('ext', 'zip')['allowed']);
        $this->assertTrue(collect($settings)->firstWhere('ext', 'rar')['allowed']);

        // Le dépôt guidé reçoit la liste de l'organisation.
        $this->actingAs($this->makeUser(RoleName::Collaborator))->getJson('/api/v1/explorer/types')->assertOk()
            ->assertJsonPath('formats', ['pdf', 'docx', 'rar'])
            ->assertJsonPath('max_mb', 500);
    }
}
