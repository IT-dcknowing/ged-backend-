<?php

namespace Tests\Feature\Documents;

use App\Enums\RoleName;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Moteur de recherche documentaire (série 2, point 20) : plusieurs mots répartis entre les
 * métadonnées, l'emplacement et le contenu, débuts de mots, filtres, extraits réservés aux comptes
 * autorisés, périmètre identique à celui de l'Explorateur.
 */
class DocumentSearchTest extends TestCase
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

    private function deposit(string $content, array $extra = [], string $type = 'FACT-ACH', ?User $by = null): Document
    {
        $id = $this->actingAs($by ?? $this->collaborator)->post('/api/v1/documents', $extra + [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-01-15',
            'tiers' => 'Orange CI',
            'label' => 'Piece de test',
            'files' => [UploadedFile::fake()->createWithContent(uniqid('piece').'.txt', $content)],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');

        return Document::query()->findOrFail($id);
    }

    private function search(User $user, array $params): array
    {
        return $this->actingAs($user)->getJson('/api/v1/search/documents?'.http_build_query($params))->assertOk()->json();
    }

    public function test_every_word_is_found_in_any_information_of_the_document(): void
    {
        $facture = $this->deposit("Prestation de maintenance\nMontant trimestriel Plateau Abidjan\n");
        $autre = $this->deposit('Releve de compte bancaire', ['tiers' => 'SGBCI', 'document_date' => '2026-03-10'], 'REL-BQ');

        // « facture » (type), « orange » (tiers), « janvier » (date du document) : trois informations différentes.
        $result = $this->search($this->collaborator, ['q' => 'facture orange janvier']);
        $this->assertSame([$facture->id], array_column($result['data'], 'id'));
        $this->assertSame(1, $result['meta']['total']);
        $hit = $result['data'][0];
        // Le nom calculé reprend le tiers : « orange » s'y trouve aussi.
        $this->assertEqualsCanonicalizing(['Type', 'Tiers', 'Nom', 'Date'], $hit['matches']);
        $this->assertSame('txt', $hit['extension']);
        $this->assertSame('2026-01-15', $hit['document_date']);
        $this->assertSame('KANGA DISTRIBUTION', $hit['client']['name']);
        $this->assertFalse($hit['shared']);
        $this->assertSame('01 Achats', $hit['folder']['name']);
        $this->assertSame('Achats', end($hit['folder']['path']));
        $this->assertNull($hit['excerpt']);

        // Un mot absent de toutes les informations écarte le document.
        $this->assertSame([], $this->search($this->collaborator, ['q' => 'facture orange fevrier'])['data']);

        // Dossier parent, client et format, sans casse ni accents.
        $this->assertSame([$facture->id], array_column($this->search($this->collaborator, ['q' => 'ACHATS kanga txt'])['data'], 'id'));
        $this->assertEqualsCanonicalizing([$facture->id, $autre->id], array_column($this->search($this->collaborator, ['q' => 'distribution'])['data'], 'id'));
        $this->assertContains('Dossier', $this->search($this->collaborator, ['q' => 'achats'])['data'][0]['matches']);
        $this->assertSame([$autre->id], array_column($this->search($this->collaborator, ['q' => 'sgbci mars'])['data'], 'id'));
    }

    public function test_the_content_is_searched_by_word_beginnings_with_an_excerpt(): void
    {
        $document = $this->deposit("Contrat de bail commercial.\nLoyer trimestriel du local situé au Plateau, Abidjan.\n");

        $result = $this->search($this->collaborator, ['q' => 'plate trimes']);
        $this->assertSame([$document->id], array_column($result['data'], 'id'));
        $this->assertSame(['Contenu'], $result['data'][0]['matches']);

        $excerpt = $result['data'][0]['excerpt'];
        $this->assertSame(['trimestriel', 'Plateau'], array_column(array_filter($excerpt, fn ($part) => $part['hit']), 'text'));
        $this->assertStringContainsString('Loyer trimestriel du local situé au Plateau, Abidjan.', implode('', array_column($excerpt, 'text')));

        // Mots trop courts ou absents : rien.
        $this->assertSame([], $this->search($this->collaborator, ['q' => 'platane'])['data']);

        // La recherche de l'en-tête et celle de l'Explorateur utilisent le même moteur.
        $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=plate')->assertOk()
            ->assertJsonPath('documents.0.id', $document->id)
            ->assertJsonPath('documents.0.in_content', true)
            ->assertJsonPath('documents_total', 1);
        $this->actingAs($this->collaborator)->getJson('/api/v1/explorer/documents?space=client&q=bail kanga')->assertOk()
            ->assertJsonPath('data.0.id', $document->id);

        // Aucun mot ni début de mot lisible en base.
        $tokens = DB::table('document_search_tokens')->where('document_id', $document->id)->pluck('token');
        $this->assertFalse($tokens->contains(fn ($t) => str_contains($t, 'plat')));
        $this->assertTrue($tokens->every(fn ($t) => strlen($t) === 64));
    }

    public function test_filters_narrow_the_results_and_a_filter_alone_is_enough(): void
    {
        $facture = $this->deposit('Facture de janvier');
        $releve = $this->deposit('Releve bancaire', ['document_date' => '2026-03-10'], 'REL-BQ');

        $typeId = DocumentType::query()->where('code', 'REL-BQ')->value('id');
        $this->assertSame([$releve->id], array_column($this->search($this->collaborator, ['type_id' => $typeId])['data'], 'id'));
        $this->assertSame([$facture->id], array_column($this->search($this->collaborator, ['date_field' => 'document', 'from' => '2026-01-01', 'to' => '2026-01-31'])['data'], 'id'));
        $this->assertCount(2, $this->search($this->collaborator, ['extension' => 'txt', 'client_id' => $this->client->id])['data']);
        $this->assertSame([], $this->search($this->collaborator, ['extension' => 'pdf'])['data']);
        $today = now()->toDateString();
        $this->assertCount(2, $this->search($this->collaborator, ['from' => $today, 'to' => $today])['data']);

        // Dossier et sous-dossiers.
        $folderId = $this->search($this->collaborator, ['q' => 'releve'])['data'][0]['folder']['id'];
        $this->assertSame([$releve->id], array_column($this->search($this->collaborator, ['folder_id' => $folderId])['data'], 'id'));

        // Ni mot ni filtre : message clair.
        $this->actingAs($this->collaborator)->getJson('/api/v1/search/documents?q=a')->assertUnprocessable()
            ->assertJsonValidationErrors(['q' => 'Saisissez au moins 2 caractères ou choisissez un filtre.']);
        $this->actingAs($this->collaborator)->getJson('/api/v1/search/documents?from=2026-02-01&to=2026-01-01')->assertUnprocessable()
            ->assertJsonValidationErrors(['to' => 'La date de fin doit suivre la date de début.']);

        $filters = $this->actingAs($this->collaborator)->getJson('/api/v1/search/documents/filters')->assertOk()->json();
        $this->assertSame(['txt'], $filters['extensions']);
        $this->assertSame(['KANGA DISTRIBUTION'], array_column($filters['clients'], 'name'));
        $this->assertContains('REL-BQ', array_column($filters['types'], 'code'));
    }

    public function test_results_respect_the_perimeter_and_shared_documents_hide_their_folder(): void
    {
        $document = $this->deposit('Note interne confidentielle sur le budget');

        // Autre département, autre organisation, compte de la plateforme : rien.
        $fiscal = Department::create(['code' => 'DEP-02', 'name' => 'Fiscalité', 'is_active' => true]);
        $outsider = $this->makeUser(RoleName::Collaborator, ['department_id' => $fiscal->id]);
        $this->assertSame([], $this->search($outsider, ['q' => 'budget'])['data']);
        $this->assertSame([], $this->search($outsider, ['q' => 'kanga'])['data']);
        $this->actingAs($outsider)->getJson('/api/v1/search/documents?folder_id='.$document->folder_id)->assertForbidden();
        $other = Company::create(['name' => 'AUTRE CABINET', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
        $stranger = $this->makeUser(RoleName::DepartmentManager, ['company_id' => $other->id]);
        $this->assertSame([], $this->search($stranger, ['q' => 'budget'])['data']);
        $this->actingAs($this->makeUser(RoleName::SuperAdmin, ['company_id' => null]))->getJson('/api/v1/search/documents?q=budget')->assertForbidden();

        // Partagé nommément : trouvé par son contenu, avec un extrait, mais sans révéler son dossier.
        $this->actingAs($this->ged)->postJson("/api/v1/documents/{$document->id}/shares", ['user_ids' => [$outsider->id]])->assertOk();
        $hit = $this->search($outsider, ['q' => 'budget'])['data'][0];
        $this->assertSame($document->id, $hit['id']);
        $this->assertTrue($hit['shared']);
        $this->assertNull($hit['folder']);
        $this->assertNotNull($hit['excerpt']);
        // Le nom d'un dossier hors de son périmètre ne le fait pas trouver.
        $this->assertSame([], $this->search($outsider, ['q' => 'achats'])['data']);
    }

    public function test_the_reindex_command_rebuilds_word_beginnings_from_the_encrypted_text(): void
    {
        $document = $this->deposit('Attestation de regularite fiscale');
        $count = DB::table('document_search_tokens')->where('document_id', $document->id)->count();

        // Index ancien (mots entiers seulement) : un début de mot ne trouve rien.
        DB::table('document_search_tokens')->where('document_id', $document->id)->delete();
        $this->assertSame([], $this->search($this->collaborator, ['q' => 'regul'])['data']);

        $this->artisan('ged:search-reindex')->assertSuccessful();

        $this->assertSame($count, DB::table('document_search_tokens')->where('document_id', $document->id)->count());
        $this->assertSame([$document->id], array_column($this->search($this->collaborator, ['q' => 'regul'])['data'], 'id'));
    }
}
