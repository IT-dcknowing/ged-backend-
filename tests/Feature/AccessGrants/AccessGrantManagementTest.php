<?php

namespace Tests\Feature\AccessGrants;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AccessGrant;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Droits par périmètre (lot 2.4, décisions P1 à P5) : un accès = compte + périmètre (client,
 * département, dossier) + mode « consultation » ou « consultation et dépôt » + date de fin
 * facultative ; les listes, fiches et documents suivent le périmètre, avec héritage vers le bas.
 */
class AccessGrantManagementTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private User $admin;

    private User $intern;

    private Department $compta;

    private Client $kanga;

    private Client $atlas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $social = Department::create(['code' => 'DEP-02', 'name' => 'Social', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->kanga = $this->client('CLI-0042', 'KANGA DISTRIBUTION', $this->compta);
        $this->atlas = $this->client('CLI-0050', 'ATLAS BTP', $social);

        $this->admin = $this->makeUser(RoleName::CompanyAdmin);
        $this->intern = $this->makeUser(RoleName::Intern, ['name' => 'Léa Zabsonré']);
    }

    private function client(string $code, string $name, Department $department): Client
    {
        $client = Client::create(['code' => $code, 'name' => $name, 'is_active' => true]);
        $client->departments()->attach($department->id);
        app(FolderService::class)->createForClient($client);
        app(ExerciseService::class)->open($client, 2026, null);

        return $client;
    }

    private function grant(User $user, string $type, int $target, string $mode = 'consultation', ?string $endsOn = null)
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/admin/access-grants', array_filter([
            'user_id' => $user->id, 'type' => $type, 'target_id' => $target, 'mode' => $mode, 'ends_on' => $endsOn,
        ]));
    }

    private function folder(Client $client, string $key): Folder
    {
        return Folder::query()->where('client_id', $client->id)->where('model_key', $key)->firstOrFail();
    }

    private function clientNames(User $user): array
    {
        return array_column($this->actingAs($user)->getJson('/api/v1/explorer/clients')->assertOk()->json('data'), 'name');
    }

    private function deposit(User $user, string $type = 'FACT-ACH')
    {
        return $this->actingAs($user)->post('/api/v1/documents', [
            'space' => 'client', 'client_id' => $this->kanga->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026, 'document_date' => '2026-03-15', 'label' => 'Piece de test',
            'files' => [UploadedFile::fake()->createWithContent('p.pdf', "%PDF-1.4\n% ".uniqid()."\n%%EOF\n")],
        ], ['Accept' => 'application/json']);
    }

    public function test_an_intern_sees_nothing_until_a_client_is_granted(): void
    {
        $this->assertSame([], $this->clientNames($this->intern));

        $this->grant($this->intern, 'client', $this->kanga->id)->assertCreated()
            ->assertJsonPath('data.target', 'CLI-0042 · KANGA DISTRIBUTION')
            ->assertJsonPath('data.mode_label', 'Consultation');

        $this->assertSame(['KANGA DISTRIBUTION'], $this->clientNames($this->intern));
        $this->actingAs($this->intern)->getJson("/api/v1/clients/{$this->kanga->id}")->assertOk();
        $this->actingAs($this->intern)->getJson("/api/v1/clients/{$this->atlas->id}")->assertForbidden();
    }

    public function test_the_consultation_mode_forbids_deposits_and_the_deposit_mode_allows_them(): void
    {
        $this->grant($this->intern, 'client', $this->kanga->id)->assertCreated();
        $this->deposit($this->intern)->assertUnprocessable()->assertJsonValidationErrors(['folder_id' => 'consultation seule']);

        $grant = AccessGrant::query()->sole();
        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/access-grants/{$grant->id}")->assertOk();
        $this->grant($this->intern, 'client', $this->kanga->id, 'depot')->assertCreated();
        $this->deposit($this->intern)->assertCreated();
    }

    public function test_a_department_grant_opens_all_its_clients(): void
    {
        $this->grant($this->intern, 'department', $this->compta->id)->assertCreated();

        $this->assertSame(['KANGA DISTRIBUTION'], $this->clientNames($this->intern));
    }

    public function test_a_folder_grant_opens_its_subtree_and_shows_its_parents_for_navigation_only(): void
    {
        $manager = $this->makeUser(RoleName::GedManager);
        $tva = $this->folder($this->kanga, 'ex/fx/tva');
        $this->deposit($manager, 'DECL-TVA')->assertCreated();
        $this->deposit($manager, 'FACT-ACH')->assertCreated();

        $this->grant($this->intern, 'folder', $tva->id)->assertCreated();

        $this->assertSame(['KANGA DISTRIBUTION'], $this->clientNames($this->intern));
        $tree = array_column($this->actingAs($this->intern)->getJson("/api/v1/explorer/tree?space=client&client_id={$this->kanga->id}")->assertOk()->json('data'), 'model_key');
        $this->assertContains('ex/fx/tva', $tree);
        $this->assertContains('ex/fx', $tree);
        $this->assertNotContains('ex/pc/ach', $tree);

        $this->assertCount(1, $this->actingAs($this->intern)->getJson("/api/v1/explorer/documents?folder_id={$tva->id}")->json('data'));
        $achats = $this->folder($this->kanga, 'ex/pc/ach');
        $this->actingAs($this->intern)->getJson("/api/v1/explorer/documents?folder_id={$achats->id}")->assertForbidden();
    }

    public function test_an_expired_grant_no_longer_counts(): void
    {
        $this->grant($this->intern, 'client', $this->kanga->id, 'consultation', now()->addDay()->toDateString())->assertCreated();
        $this->assertSame(['KANGA DISTRIBUTION'], $this->clientNames($this->intern));

        AccessGrant::query()->update(['ends_on' => now()->subDay()->toDateString()]);
        $this->assertSame([], $this->clientNames($this->intern));
        $this->actingAs($this->admin)->getJson("/api/v1/admin/access-grants?user_id={$this->intern->id}")->assertJsonPath('data.0.expired', true);
    }

    public function test_grants_are_validated_journaled_and_reserved_to_the_permission(): void
    {
        $this->grant($this->intern, 'client', 999999)->assertUnprocessable()->assertJsonValidationErrors(['target_id']);
        $this->grant($this->intern, 'folder', 999999)->assertUnprocessable()->assertJsonValidationErrors(['target_id']);
        $this->grant($this->makeUser(RoleName::Director), 'client', $this->kanga->id)->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
        $this->grant($this->intern, 'client', $this->kanga->id, 'consultation', now()->subDay()->toDateString())->assertUnprocessable()->assertJsonValidationErrors(['ends_on']);

        $this->grant($this->intern, 'client', $this->kanga->id)->assertCreated();
        $this->grant($this->intern, 'client', $this->kanga->id, 'depot')->assertUnprocessable()->assertJsonValidationErrors(['target_id']);
        $id = AccessGrant::query()->sole()->id;
        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/access-grants/{$id}")->assertOk();

        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::AccessGrantCreated->value)->count());
        $this->assertSame('CLI-0042 · KANGA DISTRIBUTION', AuditLog::query()->where('event', AuditEvent::AccessGrantRevoked->value)->sole()->details['grant']['target']);

        $ged = $this->makeUser(RoleName::GedManager);
        $this->actingAs($ged)->postJson('/api/v1/admin/access-grants', ['user_id' => $this->intern->id, 'type' => 'client', 'target_id' => $this->kanga->id, 'mode' => 'consultation'])->assertForbidden();
        $targets = $this->actingAs($this->admin)->getJson("/api/v1/admin/access-grants/targets?client_id={$this->kanga->id}")->assertOk()->json();
        $this->assertContains('KANGA DISTRIBUTION', array_column($targets['clients'], 'name'));
        $this->assertNotEmpty($targets['folders']);
    }
}
