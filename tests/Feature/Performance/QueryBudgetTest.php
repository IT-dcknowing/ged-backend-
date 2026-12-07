<?php

namespace Tests\Feature\Performance;

use App\Enums\RoleName;
use App\Models\Client;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Budget de requêtes SQL (optimisation du 01/12/2026) : le nombre de requêtes d'un écran ne doit pas
 * grandir avec le nombre de lignes affichées (pas de requête par document ni par client).
 */
class QueryBudgetTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private User $ged;

    /** @var list<Client> */
    private array $clients = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');
        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->ged = $this->makeUser(RoleName::GedManager);
    }

    private function addClient(): Client
    {
        $n = count($this->clients) + 1;
        $client = Client::create(['code' => sprintf('CLI-%04d', 100 + $n), 'name' => 'CLIENT '.$n, 'is_active' => true]);
        $client->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($client);
        app(ExerciseService::class)->open($client, 2026, null);

        return $this->clients[] = $client;
    }

    private function deposit(Client $client, int $count, string $type = 'FACT-ACH', array $extra = []): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->actingAs($this->ged)->post('/api/v1/documents', $extra + [
                'space' => 'client',
                'client_id' => $client->id,
                'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
                'exercise' => 2026,
                'document_date' => '2026-03-15',
                'tiers' => 'Orange CI',
                'label' => 'Facture '.$client->id.'-'.$i.'-'.uniqid(),
                'files' => [UploadedFile::fake()->createWithContent('f.txt', 'facture '.uniqid('', true))],
            ], ['Accept' => 'application/json'])->assertCreated();
        }
    }

    private function queries(string $url, ?User $as = null): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->actingAs($as ?? $this->ged)->getJson($url)->assertOk();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $count;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function measure(string $url, callable $grow): array
    {
        $small = $this->queries($url);
        $grow();
        $large = $this->queries($url);

        return [$small, $large];
    }

    public function test_document_lists_do_not_query_per_document(): void
    {
        $client = $this->addClient();
        $this->deposit($client, 2);
        $folder = Document::query()->value('folder_id');

        [$small, $large] = $this->measure("/api/v1/explorer/documents?folder_id={$folder}", fn () => $this->deposit($client, 10));
        $this->assertLessThanOrEqual($small, $large, "Explorateur : $small requêtes pour 2 documents, $large pour 12.");

        [$small, $large] = $this->measure("/api/v1/explorer/documents?space=client&client_id={$client->id}&q=facture", fn () => $this->deposit($client, 3));
        $this->assertLessThanOrEqual($small, $large, "Recherche de l'Explorateur : $small puis $large requêtes.");

        [$small, $large] = $this->measure('/api/v1/search?q=facture', fn () => $this->deposit($client, 3));
        $this->assertLessThanOrEqual($small, $large, "Recherche globale : $small puis $large requêtes.");
    }

    public function test_validation_and_trash_lists_do_not_query_per_document(): void
    {
        $client = $this->addClient();
        $this->makeUser(RoleName::Director);
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $this->deposit($client, 2, 'RAPP');

        [$small, $large] = $this->measure('/api/v1/validations', fn () => $this->deposit($client, 8, 'RAPP'));
        $this->assertLessThanOrEqual($small, $large, "Validations : $small puis $large requêtes.");

        // Administrateur : recherche des documents sans valideur comprise (liste et tableau de bord).
        foreach (['/api/v1/validations', '/api/v1/dashboard'] as $url) {
            $small = $this->queries($url, $admin);
            $this->deposit($client, 8, 'RAPP');
            $large = $this->queries($url, $admin);
            $this->assertLessThanOrEqual($small, $large, "{$url} (administrateur) : $small puis $large requêtes.");
        }

        $ids = Document::query()->pluck('id')->all();
        $this->actingAs($this->ged)->postJson('/api/v1/documents/bulk/trash', ['ids' => array_slice($ids, 0, 2)])->assertOk();
        [$small, $large] = $this->measure("/api/v1/explorer/trash?space=client&client_id={$client->id}",
            fn () => $this->actingAs($this->ged)->postJson('/api/v1/documents/bulk/trash', ['ids' => array_slice($ids, 2, 6)])->assertOk());
        $this->assertLessThanOrEqual($small, $large, "Corbeille : $small puis $large requêtes.");
    }

    public function test_client_screens_do_not_query_per_client(): void
    {
        $this->addClient();
        $this->addClient();

        foreach (['/api/v1/permanent-folders', '/api/v1/clients', '/api/v1/explorer/clients', '/api/v1/archives', '/api/v1/dashboard'] as $url) {
            [$small, $large] = $this->measure($url, function () {
                for ($i = 0; $i < 4; $i++) {
                    $this->addClient();
                }
            });
            $this->assertLessThanOrEqual($small, $large, "$url : $small requêtes pour ".(count($this->clients) - 4)." clients, $large pour ".count($this->clients).'.');
        }
    }
}
