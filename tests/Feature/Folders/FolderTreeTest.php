<?php

namespace Tests\Feature\Folders;

use App\Enums\AuditEvent;
use App\Enums\FolderKind;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\Folder;
use App\Services\Organisation\FolderService;
use Database\Seeders\FolderTreeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Arborescence de l'Explorateur (décisions X1, X2, X7 du 29/11/2026) : Espace Cabinet, dossier
 * client, dossiers à accès restreint, dossiers ajoutés (niveaux, noms, renommage, déplacement).
 */
class FolderTreeTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Department $fiscal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $this->fiscal = Department::create(['code' => 'DEP-02', 'name' => 'Fiscalité', 'is_active' => true]);

        app(FolderService::class)->ensureCabinetTree();
    }

    /* ------------------------------------------------------------ modèle */

    public function test_the_cabinet_space_has_its_nine_rubrics_with_three_permissions_and_confidentiality(): void
    {
        $roots = Folder::query()->where('space', 'cabinet')->whereNull('parent_id')->orderBy('position')->get();

        $this->assertSame(
            ['Direction', 'Ressources humaines', 'Finance cabinet', 'Qualité et conformité', 'Modèles', 'Documentation', 'Commercial', 'Archives clients', 'Partagés avec tous'],
            $roots->pluck('name')->all(),
        );
        $this->assertSame(['01', '02', '03', '04', '05', '06', '07', '08', '09'], $roots->pluck('code')->all());
        $this->assertSame(
            ['espaces.direction', 'espaces.rh', 'espaces.archives'],
            $roots->whereNotNull('permission')->pluck('permission')->values()->all(),
        );
        // Confidentialité (07/12/2026) : seules Modèles, Documentation et Partagés avec tous sont ouvertes à tous.
        $this->assertSame(['Modèles', 'Documentation', 'Partagés avec tous'], $roots->where('access_level', 'tous')->pluck('name')->values()->all());
    }

    public function test_creating_a_client_generates_its_folder_from_the_model(): void
    {
        $client = $this->makeClient('CLI-0001', 'KANGA DISTRIBUTION', [$this->compta]);
        $root = Folder::query()->where('client_id', $client->id)->whereNull('parent_id')->sole();

        $this->assertSame('CLI-0001', $root->path);
        $this->assertSame(FolderKind::Client, $root->kind);
        $this->assertSame(
            ['À classer', '00_PERMANENT'],
            Folder::query()->where('parent_id', $root->id)->orderBy('position')->pluck('name')->all(),
        );

        $permanent = Folder::query()->where('client_id', $client->id)->where('model_key', 'perm')->sole();
        $this->assertSame(
            ['Juridique', 'Fiscal', 'Social', 'Comptable', 'Banques', 'Relation cabinet'],
            Folder::query()->where('parent_id', $permanent->id)->orderBy('position')->pluck('name')->all(),
        );

        $kyc = Folder::query()->where('client_id', $client->id)->where('model_key', 'perm/rel/kyc')->sole();
        $this->assertSame('espaces.kyc', $kyc->permission);
        $this->assertSame(3, $kyc->level);
        $this->assertFalse($kyc->client_visible);
    }

    public function test_the_sync_command_and_the_seeder_are_idempotent(): void
    {
        $client = Client::create(['code' => 'CLI-0007', 'name' => 'CLIENT SANS DOSSIER', 'is_active' => true]);

        $this->artisan('ged:folders-sync')->assertSuccessful();
        $count = Folder::query()->count();
        $this->assertSame(1, Folder::query()->where('client_id', $client->id)->whereNull('parent_id')->count());

        $this->artisan('ged:folders-sync')->assertSuccessful();
        $this->seed(FolderTreeSeeder::class);

        $this->assertSame($count, Folder::query()->count());
    }

    /* ------------------------------------------------------------ visibilité */

    public function test_the_tree_only_shows_the_clients_visible_to_the_account(): void
    {
        $mine = $this->makeClient('CLI-0001', 'CLIENT COMPTA', [$this->compta]);
        $other = $this->makeClient('CLI-0002', 'CLIENT FISCAL', [$this->fiscal]);
        $user = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);

        $this->actingAs($user)->getJson("/api/v1/explorer/tree?space=client&client_id={$mine->id}")->assertOk()
            ->assertJsonFragment(['name' => 'À classer']);
        $this->actingAs($user)->getJson("/api/v1/explorer/tree?space=client&client_id={$other->id}")->assertNotFound();

        $clients = collect($this->actingAs($user)->getJson('/api/v1/explorer/clients')->assertOk()->json('data'))->pluck('code');
        $this->assertSame(['CLI-0001'], $clients->all());
    }

    public function test_restricted_folders_follow_the_permissions(): void
    {
        $client = $this->makeClient('CLI-0001', 'CLIENT COMPTA', [$this->compta]);

        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $cabinet = collect($this->actingAs($collaborator)->getJson('/api/v1/explorer/tree?space=cabinet')->json('data'))->pluck('name');
        $this->assertNotContains('Direction', $cabinet);
        $this->assertNotContains('Ressources humaines', $cabinet);
        $this->assertContains('Modèles', $cabinet);
        $clientTree = collect($this->actingAs($collaborator)->getJson("/api/v1/explorer/tree?space=client&client_id={$client->id}")->json('data'))->pluck('name');
        $this->assertNotContains('KYC / LBC-FT', $clientTree);
        $this->assertContains('Lettre de mission', $clientTree);

        $director = $this->makeUser(RoleName::Director);
        $cabinet = collect($this->actingAs($director)->getJson('/api/v1/explorer/tree?space=cabinet')->json('data'))->pluck('name');
        $this->assertContains('Direction', $cabinet);
        $this->assertContains('Ressources humaines', $cabinet);
        $this->assertNotContains('Archives clients', $cabinet);
        $clientTree = collect($this->actingAs($director)->getJson("/api/v1/explorer/tree?space=client&client_id={$client->id}")->json('data'))->pluck('name');
        $this->assertContains('KYC / LBC-FT', $clientTree);
    }

    public function test_the_platform_account_and_guests_have_no_access(): void
    {
        $this->getJson('/api/v1/explorer/tree?space=cabinet')->assertUnauthorized();
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/explorer/tree?space=cabinet')->assertForbidden();
    }

    /* ------------------------------------------------------------ dossiers ajoutés */

    public function test_a_folder_can_be_added_down_to_four_levels_under_the_client(): void
    {
        $client = $this->makeClient('CLI-0001', 'CLIENT', [$this->compta]);
        $manager = $this->makeUser(RoleName::GedManager);
        $banques = $this->modelFolder($client, 'perm/bq');

        $id = $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $banques->id, 'name' => 'Compte SGBCI'])
            ->assertCreated()->assertJsonPath('data.code', '01')->assertJsonPath('data.level', 3)->json('data.id');
        $sub = $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $id, 'name' => 'Relevés 2026'])
            ->assertCreated()->assertJsonPath('data.level', 4)->json('data.id');

        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $sub, 'name' => 'Trop profond'])
            ->assertUnprocessable()->assertJsonValidationErrors(['parent_id' => 'profondeur maximale']);

        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::FolderCreated->value)->count());
    }

    public function test_the_cabinet_space_allows_three_levels_and_the_inbox_none(): void
    {
        $client = $this->makeClient('CLI-0001', 'CLIENT', [$this->compta]);
        $manager = $this->makeUser(RoleName::GedManager);
        $modeles = Folder::query()->where('space', 'cabinet')->where('model_key', 'cab/mod')->sole();

        $l2 = $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $modeles->id, 'name' => 'Lettres'])->assertCreated()->json('data.id');
        $l3 = $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $l2, 'name' => 'Relances'])->assertCreated()->json('data.id');
        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $l3, 'name' => 'Niveau 4'])->assertUnprocessable();

        $inbox = $this->modelFolder($client, 'inbox');
        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $inbox->id, 'name' => 'Sous-dossier'])->assertForbidden();
    }

    public function test_names_are_validated_and_unique_without_case(): void
    {
        $client = $this->makeClient('CLI-0001', 'CLIENT', [$this->compta]);
        $manager = $this->makeUser(RoleName::GedManager);
        $banques = $this->modelFolder($client, 'perm/bq');

        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $banques->id, 'name' => 'Compte SGBCI'])->assertCreated();
        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $banques->id, 'name' => 'compte sgbci'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'déjà']);
        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $banques->id, 'name' => 'Nom/Interdit'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }

    public function test_folder_management_requires_the_permission_and_the_client_scope(): void
    {
        $other = $this->makeClient('CLI-0002', 'CLIENT FISCAL', [$this->fiscal]);
        $parent = $this->modelFolder($other, 'perm/bq');

        $this->actingAs($this->makeUser(RoleName::Auditor))->postJson('/api/v1/folders', ['parent_id' => $parent->id, 'name' => 'X'])->assertForbidden();
        $this->actingAs($this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->compta->id]))
            ->postJson('/api/v1/folders', ['parent_id' => $parent->id, 'name' => 'X'])->assertForbidden();
    }

    public function test_a_model_folder_is_renamed_for_one_client_but_fixed_roots_are_not(): void
    {
        $first = $this->makeClient('CLI-0001', 'CLIENT A', [$this->compta]);
        $second = $this->makeClient('CLI-0002', 'CLIENT B', [$this->compta]);
        $manager = $this->makeUser(RoleName::GedManager);

        $banques = $this->modelFolder($first, 'perm/bq');
        $this->actingAs($manager)->patchJson("/api/v1/folders/{$banques->id}", ['name' => 'Banques et emprunts'])
            ->assertOk()->assertJsonPath('data.path', 'CLI-0001/00_PERMANENT/Banques et emprunts');
        $this->assertSame('Banques', $this->modelFolder($second, 'perm/bq')->name);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::FolderRenamed->value)->count());

        $permanent = $this->modelFolder($first, 'perm');
        $this->actingAs($manager)->patchJson("/api/v1/folders/{$permanent->id}", ['name' => 'Permanent'])->assertUnprocessable();
    }

    public function test_an_added_folder_moves_with_its_content_and_is_deleted_only_when_empty(): void
    {
        $client = $this->makeClient('CLI-0001', 'CLIENT', [$this->compta]);
        $manager = $this->makeUser(RoleName::GedManager);
        $banques = $this->modelFolder($client, 'perm/bq');
        $juridique = $this->modelFolder($client, 'perm/jur');

        $folder = $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $banques->id, 'name' => 'Comptes'])->json('data.id');
        $child = $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $folder, 'name' => 'SGBCI'])->json('data.id');

        $this->actingAs($manager)->postJson("/api/v1/folders/{$folder}/move", ['destination_id' => $juridique->id])
            ->assertOk()->assertJsonPath('data.path', 'CLI-0001/00_PERMANENT/Juridique/Comptes');
        $this->assertSame('CLI-0001/00_PERMANENT/Juridique/Comptes/SGBCI', Folder::query()->find($child)->path);

        // Un dossier du modèle ne se déplace pas ; un dossier ne va pas dans son propre contenu.
        $this->actingAs($manager)->postJson("/api/v1/folders/{$banques->id}/move", ['destination_id' => $juridique->id])->assertUnprocessable();
        $this->actingAs($manager)->postJson("/api/v1/folders/{$folder}/move", ['destination_id' => $child])->assertUnprocessable();

        $this->actingAs($manager)->deleteJson("/api/v1/folders/{$folder}")->assertUnprocessable()->assertJsonValidationErrors(['folder' => 'Videz']);
        $this->actingAs($manager)->deleteJson("/api/v1/folders/{$child}")->assertOk();
        $this->actingAs($manager)->deleteJson("/api/v1/folders/{$folder}")->assertOk();
        $this->actingAs($manager)->deleteJson("/api/v1/folders/{$juridique->id}")->assertUnprocessable();
    }

    /**
     * @param  list<Department>  $departments
     */
    private function makeClient(string $code, string $name, array $departments): Client
    {
        $client = Client::create(['code' => $code, 'name' => $name, 'is_active' => true]);
        $client->departments()->attach(array_map(fn (Department $department) => $department->id, $departments));

        app(FolderService::class)->createForClient($client);

        return $client;
    }

    private function modelFolder(Client $client, string $key): Folder
    {
        return Folder::query()->where('client_id', $client->id)->where('model_key', $key)->firstOrFail();
    }
}
