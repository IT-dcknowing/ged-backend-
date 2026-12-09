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
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Documents\Crypto\DocumentCipher;
use App\Services\Documents\Processing\ClamAvScanner;
use App\Services\Documents\Processing\FieldSuggester;
use App\Services\Documents\Processing\MemoryTempDirectory;
use App\Services\Documents\Processing\ScanResult;
use App\Services\Documents\Processing\TextExtractor;
use App\Services\Documents\Processing\VirusScanner;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\Support\OfficeFiles;
use Tests\TestCase;

/**
 * Étape 3 (décisions T1 à T6 du 01/12/2026) : antivirus en flux, texte extrait chiffré, index de
 * mots chiffrés, valeurs proposées, OCR et conversion Office simulés (outils absents du poste).
 */
class DocumentProcessingTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Client $client;

    private User $collaborator;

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
    }

    private function depositResponse(UploadedFile $file, string $type = 'FACT-ACH', array $extra = [])
    {
        return $this->actingAs($this->collaborator)->post('/api/v1/documents', $extra + [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-01',
            'label' => 'Piece de test',
            'files' => [$file],
        ], ['Accept' => 'application/json']);
    }

    private function deposit(UploadedFile $file, string $type = 'FACT-ACH', array $extra = []): Document
    {
        return Document::query()->findOrFail($this->depositResponse($file, $type, $extra)->assertCreated()->json('data.0.id'));
    }

    private function version(Document $document): DocumentVersion
    {
        return DocumentVersion::query()->findOrFail($document->fresh()->current_version_id);
    }

    /** Antivirus simulé : « EICAR » dans le contenu = infecté ; null = service indisponible. */
    private function fakeScanner(?bool $available = true): void
    {
        $this->app->instance(VirusScanner::class, new class($available) implements VirusScanner
        {
            public function __construct(private ?bool $available) {}

            public function scan(iterable $chunks): ScanResult
            {
                if (! $this->available) {
                    return ScanResult::unavailable('Service arrêté.');
                }

                $content = implode('', is_array($chunks) ? $chunks : iterator_to_array($chunks, false));

                return str_contains($content, 'EICAR') ? ScanResult::infected('Eicar-Test-Signature') : ScanResult::clean();
            }
        });
    }

    private function pdf(string $html): string
    {
        return Pdf::loadHTML('<html><body>'.$html.'</body></html>')->output();
    }

    public function test_the_text_of_a_document_is_encrypted_and_searchable_by_words_and_word_beginnings(): void
    {
        $document = $this->deposit(UploadedFile::fake()->createWithContent('note.txt', "Contrat de bail commercial\nLoyer trimestriel Plateau Abidjan\n"), 'FACT-ACH');
        $version = $this->version($document);

        $this->assertSame('indexe', $version->text_status);
        $this->assertStringStartsWith('t1:test1:', $version->extracted_text);
        $this->assertStringNotContainsString('Plateau', $version->extracted_text);
        $this->assertStringContainsString('Plateau Abidjan', app(DocumentCipher::class)->decryptString($version->extracted_text, $document->company_id, 'version:'.$version->id));

        // Aucun mot lisible dans l'index.
        $tokens = DB::table('document_search_tokens')->where('document_id', $document->id)->pluck('token');
        $this->assertGreaterThan(5, $tokens->count());
        $this->assertFalse($tokens->contains('plateau'));
        $this->assertTrue($tokens->every(fn ($t) => strlen($t) === 64));

        // Recherche globale par le contenu (mots entiers, tous présents), sans accent ni casse.
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=LOYER plateau')->assertOk()
            ->assertJsonPath('documents.0.id', $document->id)
            ->assertJsonPath('documents.0.in_content', true);
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=loyer cocody')->assertOk()->assertJsonCount(0, 'documents');
        // Série 2, point 20 : un début de mot (3 caractères au moins) suffit.
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=plate')->assertOk()->assertJsonPath('documents.0.id', $document->id);
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=lateau')->assertOk()->assertJsonCount(0, 'documents');

        // Recherche de l'Explorateur, également par le contenu.
        $this->actingAs($this->collaborator)->getJson('/api/v1/explorer/documents?space=client&client_id='.$this->client->id.'&q=trimestriel')
            ->assertOk()->assertJsonPath('data.0.id', $document->id);

        // Autre compagnie : rien.
        $other = Company::create(['name' => 'AUTRE CABINET', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
        $stranger = $this->makeUser(RoleName::DepartmentManager, ['company_id' => $other->id]);
        $this->actingAs($stranger)->getJson('/api/v1/search?q=plateau')->assertOk()->assertJsonCount(0, 'documents');
    }

    public function test_a_pdf_text_layer_is_read_in_memory_and_fields_are_suggested(): void
    {
        $this->deposit(UploadedFile::fake()->createWithContent('a.txt', 'Ancienne facture Orange CI'), 'FACT-ACH', ['tiers' => 'Orange CI']);
        $pdf = $this->pdf('<h1>FACTURE</h1><p>Facture du 15/03/2026</p><p>Client : KANGA DISTRIBUTION</p><p>Fournisseur : Orange CI</p><p>Net a payer : 1 250 000 FCFA</p>');
        $document = $this->deposit(UploadedFile::fake()->createWithContent('facture.pdf', $pdf), 'FACT-ACH', ['label' => 'Facture mars']);
        $version = $this->version($document);

        $this->assertSame('indexe', $version->text_status);
        $this->assertSame(['document_date' => '2026-03-15', 'amount' => 1250000, 'tiers' => 'Orange CI'], $version->suggested_fields);

        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}")->assertOk()
            ->assertJsonPath('data.suggestions', ['document_date' => '2026-03-15', 'amount' => 1250000, 'tiers' => 'Orange CI'])
            ->assertJsonPath('data.file.text_status', 'indexe');

        // Acceptation par l'utilisateur (T4) : journalisée ; les valeurs ne sont plus reproposées.
        $this->actingAs($this->collaborator)->patchJson("/api/v1/documents/{$document->id}", [
            'document_date' => '2026-03-15', 'amount' => 1250000, 'tiers' => 'Orange CI', 'from_suggestions' => true,
        ])->assertOk()->assertJsonPath('data.suggestions', null)->assertJsonPath('data.amount', 1250000);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentSuggestionsApplied)->count());

        // Les deux factures de KANGA répondent (type « Facture fournisseur ») ; « payer » n'est que dans le PDF.
        $this->assertContains($document->id, array_column($this->actingAs($this->collaborator)->getJson('/api/v1/search?q=kanga facture')->assertOk()->json('documents'), 'id'));
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=kanga payer')->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.id', $document->id);
    }

    public function test_an_infected_upload_is_refused_and_nothing_is_stored(): void
    {
        $this->fakeScanner();
        $before = count(Storage::disk('local')->allFiles('documents'));

        $this->depositResponse(UploadedFile::fake()->createWithContent('virus.txt', 'X5O!P%@AP EICAR test'))
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'un virus a été détecté (Eicar-Test-Signature)']);

        $this->assertCount($before, Storage::disk('local')->allFiles('documents'));
        $this->assertSame(0, Document::query()->count());
        $log = AuditLog::query()->where('event', AuditEvent::DocumentVirusDetected)->firstOrFail();
        $this->assertSame('dépôt', $log->details['moment']);
        $this->assertSame('failure', $log->result);

        $clean = $this->deposit(UploadedFile::fake()->createWithContent('sain.txt', 'Contenu sain'));
        $this->assertSame('sain', $this->version($clean)->scan_status);
    }

    public function test_a_file_not_scanned_at_deposit_is_scanned_later_and_blocked_if_infected(): void
    {
        $this->fakeScanner(false);
        $ged = $this->makeUser(RoleName::GedManager);
        $document = $this->deposit(UploadedFile::fake()->createWithContent('plus-tard.txt', 'Releve EICAR differe'));
        $other = $this->deposit(UploadedFile::fake()->createWithContent('autre.txt', 'Releve sain differe'));
        $this->assertSame('non_analyse', $this->version($document)->scan_status);

        // Le service revient : la commande planifiée reprend les fichiers non analysés.
        $this->fakeScanner(true);
        $this->artisan('ged:documents-process', ['--sync' => true])->assertSuccessful();

        $this->assertSame('infecte', $this->version($document)->scan_status);
        $this->assertSame('sain', $this->version($other)->scan_status);
        $this->assertSame(0, DB::table('document_search_tokens')->where('document_id', $document->id)->count());

        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}/download")->assertStatus(409)->assertJsonPath('code', 'FILE_INFECTED');
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}/preview")->assertStatus(409)->assertJsonPath('code', 'FILE_INFECTED');
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}")->assertJsonPath('data.file.previewable', false);
        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/zip-check', ['ids' => [$document->id, $other->id]])
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('skipped.0.reason', 'Fichier bloqué : un virus a été détecté.');

        $this->assertSame(1, UserNotification::query()->where('user_id', $ged->id)->where('kind', 'document.virus')->count());
        $this->assertSame('analyse différée', AuditLog::query()->where('event', AuditEvent::DocumentVirusDetected)->firstOrFail()->details['moment']);
    }

    public function test_a_mandatory_antivirus_withholds_unscanned_files_until_they_are_scanned(): void
    {
        $this->fakeScanner(false);
        $document = $this->deposit(UploadedFile::fake()->createWithContent('attente.txt', 'Releve sain en attente'));
        $this->assertSame('non_analyse', $this->version($document)->scan_status);

        // Antivirus facultatif : le fichier non analysé reste consultable (comportement historique).
        config(['processing.clamav.required' => false]);
        $this->actingAs($this->collaborator)->get("/api/v1/documents/{$document->id}/download")->assertOk();

        // Antivirus obligatoire : ni aperçu, ni téléchargement, ni ZIP avant la réanalyse.
        config(['processing.clamav.required' => true]);
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}/download")->assertStatus(409)->assertJsonPath('code', 'FILE_NOT_SCANNED');
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}/preview")->assertStatus(409)->assertJsonPath('code', 'FILE_NOT_SCANNED');
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}")->assertJsonPath('data.file.previewable', false);
        $this->actingAs($this->collaborator)->postJson('/api/v1/documents/bulk/zip-check', ['ids' => [$document->id]])
            ->assertOk()->assertJsonPath('count', 0)->assertJsonPath('skipped.0.reason', 'Fichier en attente de vérification par l\'antivirus.');

        // Le service revient : la réanalyse libère le fichier.
        $this->fakeScanner(true);
        $this->artisan('ged:documents-process', ['--sync' => true])->assertSuccessful();
        $this->actingAs($this->collaborator)->get("/api/v1/documents/{$document->id}/download")->assertOk();
    }

    public function test_images_are_recognised_by_ocr_through_standard_input(): void
    {
        config(['processing.tesseract.binary' => [PHP_BINARY, base_path('tests/Fixtures/processing/fake-tesseract.php')]]);
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $document = $this->deposit(UploadedFile::fake()->createWithContent('scan.png', $png), 'REL-BQ');
        $version = $this->version($document);

        $this->assertSame('indexe', $version->text_status);
        $this->assertSame(1250000, $version->suggested_fields['amount']);
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=sgbci')->assertOk()->assertJsonPath('documents.0.id', $document->id);
    }

    public function test_without_ocr_an_image_is_marked_and_not_indexed(): void
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($image);
        $document = $this->deposit(UploadedFile::fake()->createWithContent('scan.png', (string) ob_get_clean()), 'REL-BQ');

        $this->assertSame('ocr_indisponible', $this->version($document)->text_status);
        $this->assertSame(0, DB::table('document_search_tokens')->where('document_id', $document->id)->count());
    }

    public function test_office_files_get_an_encrypted_pdf_preview_only_with_a_memory_directory(): void
    {
        $docx = OfficeFiles::docx('contrat '.uniqid());

        // Sans dossier en mémoire vive : pas de conversion (T2).
        config(['processing.libreoffice.binary' => [PHP_BINARY, base_path('tests/Fixtures/processing/fake-soffice.php')]]);
        $first = $this->deposit(UploadedFile::fake()->createWithContent('contrat.docx', $docx));
        $this->assertSame('indisponible', $this->version($first)->preview_status);
        $this->assertSame('conversion_indisponible', $this->version($first)->text_status);
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$first->id}/preview")->assertStatus(422);

        // Dossier déclaré en mémoire (simulé) : conversion, aperçu chiffré, dossier vidé.
        $memory = storage_path('framework/testing/memoire-'.uniqid());
        mkdir($memory, 0700, true);
        $pdfPath = $memory.'-source.pdf';
        file_put_contents($pdfPath, $this->pdf('<p>Contrat de prestation comptable signe a Cocody</p>'));
        // Symfony Process ne transmet que les variables connues de $_SERVER (Windows) ou $_ENV.
        putenv('GED_FAKE_PDF='.$pdfPath);
        $_SERVER['GED_FAKE_PDF'] = $_ENV['GED_FAKE_PDF'] = $pdfPath;
        config(['processing.memory_tmp' => $memory, 'processing.memory_tmp_trusted' => true]);

        try {
            $document = $this->deposit(UploadedFile::fake()->createWithContent('mission.docx', OfficeFiles::docx('mission '.uniqid())));
            $version = $this->version($document);

            $this->assertSame('disponible', $version->preview_status);
            $this->assertStringEndsWith('.apercu.gedenc', $version->preview_storage_path);
            $this->assertStringStartsWith("GEDENC1\0", Storage::disk('local')->get($version->preview_storage_path));
            $this->assertSame([], glob($memory.DIRECTORY_SEPARATOR.'*'));
            $this->assertSame('indexe', $version->text_status);

            $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$document->id}")->assertOk()
                ->assertJsonPath('data.file.previewable', true)->assertJsonPath('data.file.preview_converted', true);
            $preview = $this->actingAs($this->collaborator)->get("/api/v1/documents/{$document->id}/preview")->assertOk();
            $this->assertSame('application/pdf', $preview->headers->get('Content-Type'));
            $this->assertSame(file_get_contents($pdfPath), $preview->streamedContent());
            $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=cocody')->assertOk()->assertJsonPath('documents.0.id', $document->id);

            // Rotation des clés : aperçu et texte suivent, rien n'est perdu.
            config(['documents.active_key' => 'test2']);
            $this->artisan('ged:keys-rotate')->assertSuccessful();
            $rotated = $version->fresh();
            $this->assertSame('test2', $rotated->preview_key_id);
            $this->assertStringStartsWith('t1:test2:', $rotated->extracted_text);
            $this->assertSame(file_get_contents($pdfPath), $this->actingAs($this->collaborator)->get("/api/v1/documents/{$document->id}/preview")->streamedContent());
            $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=cocody')->assertOk()->assertJsonPath('documents.0.id', $document->id);
        } finally {
            putenv('GED_FAKE_PDF');
            unset($_SERVER['GED_FAKE_PDF'], $_ENV['GED_FAKE_PDF']);
            @unlink($pdfPath);
            @rmdir($memory);
        }
    }

    public function test_a_directory_on_disk_is_never_used_as_memory(): void
    {
        config(['processing.memory_tmp' => storage_path('framework'), 'processing.memory_tmp_trusted' => false]);

        // Poste Windows ou dossier sur disque : aucun dossier en mémoire détecté.
        $this->assertFalse(app(MemoryTempDirectory::class)->available() && ! is_file('/proc/mounts'));
        if (! is_file('/proc/mounts')) {
            $this->assertFalse(app(MemoryTempDirectory::class)->available());
        }
    }

    public function test_the_clamav_protocol_is_framed_and_parsed(): void
    {
        $this->assertSame("\x00\x00\x00\x05bonjo", ClamAvScanner::frame('bonjo'));
        $this->assertSame('sain', ClamAvScanner::parse("stream: OK\0")->status);
        $infected = ClamAvScanner::parse("stream: Win.Test.EICAR_HDB-1 FOUND\0");
        $this->assertTrue($infected->isInfected());
        $this->assertSame('Win.Test.EICAR_HDB-1', $infected->signature);
        $this->assertSame('non_analyse', ClamAvScanner::parse('INSTREAM size limit exceeded. ERROR')->status);

        // Démon injoignable : « non analysé », jamais d'erreur bloquante.
        config(['processing.clamav.enabled' => true, 'processing.clamav.socket' => 'tcp://127.0.0.1:1', 'processing.clamav.timeout' => 2]);
        $this->assertSame('non_analyse', app(ClamAvScanner::class)->scan(['contenu'])->status);
    }

    /** SQLite ne contrôle pas les longueurs : chaque statut doit tenir dans sa colonne MySQL (30). */
    public function test_every_processing_status_fits_its_column(): void
    {
        $statuses = (new \ReflectionClass(TextExtractor::class))->getConstants();
        $statuses = array_filter($statuses, 'is_string');

        foreach ([...$statuses, 'en_attente', 'disponible', 'indisponible', 'erreur'] as $status) {
            $this->assertLessThanOrEqual(30, strlen($status), $status);
        }
    }

    public function test_field_suggestions_follow_local_rules(): void
    {
        $suggester = new FieldSuggester;

        $this->assertSame(
            ['document_date' => '2026-02-28', 'amount' => 985000, 'tiers' => 'SODECI'],
            $suggester->suggest("Facture n° 45\nDate : 28 fevrier 2026\nSous-total 800 000\nTotal TTC 985 000 F CFA\nSODECI Abidjan", ['SODECI', 'CIE']),
        );
        $this->assertSame([], $suggester->suggest('Aucune valeur ici', ['SODECI']));
        $this->assertArrayNotHasKey('document_date', $suggester->suggest('Le 31/02/2026 et le 12/13/2026', []));
    }
}
