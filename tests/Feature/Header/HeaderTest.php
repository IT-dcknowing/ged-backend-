<?php

namespace Tests\Feature\Header;

use App\Enums\RoleName;
use App\Models\Client;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * En-tête (maquette : renderHeader, décisions N1 à N3) : notifications internes selon les
 * Paramètres, synthèse hebdomadaire, recherche globale dans le périmètre.
 */
class HeaderTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Client $kanga;

    private User $collaborator;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $social = Department::create(['code' => 'DEP-02', 'name' => 'Social', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->kanga = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->kanga->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($this->kanga);
        app(ExerciseService::class)->open($this->kanga, 2026, null);
        $atlas = Client::create(['code' => 'CLI-0050', 'name' => 'ATLAS BTP', 'is_active' => true]);
        $atlas->departments()->attach($social->id);
        app(FolderService::class)->createForClient($atlas);

        $this->collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id, 'name' => 'Yann Gomis']);
        $this->manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->compta->id, 'name' => 'Jean-Baptiste Koffi']);
        $this->makeUser(RoleName::DepartmentManager, ['department_id' => $social->id, 'name' => 'Autre responsable']);
    }

    private function depositTva(): int
    {
        return $this->actingAs($this->collaborator)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->kanga->id,
            'document_type_id' => DocumentType::query()->where('code', 'DECL-TVA')->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA octobre',
            'tiers' => 'DGI',
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% tva\n%%EOF\n")],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
    }

    public function test_a_submitted_document_notifies_the_department_managers_then_the_depositor(): void
    {
        $id = $this->depositTva();

        $mine = $this->actingAs($this->manager)->getJson('/api/v1/notifications')->assertOk();
        $this->assertSame(1, $mine->json('unread'));
        $this->assertStringContainsString('TVA octobre', $mine->json('data.0.text'));
        $this->assertSame('/validations', $mine->json('data.0.link'));
        $this->assertSame(0, UserNotification::query()->withoutGlobalScopes()->whereHas('user', fn ($q) => $q->where('name', 'Autre responsable'))->count());
        $this->assertSame(0, $this->actingAs($this->collaborator)->getJson('/api/v1/notifications')->json('unread'));

        $this->actingAs($this->manager)->postJson("/api/v1/documents/{$id}/reject", ['reason' => 'Annexes manquantes à joindre'])->assertOk();
        $note = $this->actingAs($this->collaborator)->getJson('/api/v1/notifications')->json('data.0');
        $this->assertSame('circle-x', $note['icon']);
        $this->assertStringContainsString('Annexes manquantes à joindre', $note['text']);
    }

    public function test_notifications_follow_the_settings_and_can_be_marked_as_read(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $this->actingAs($admin)->patchJson('/api/v1/settings', ['settings' => ['notify.deposit' => false]])->assertOk();
        $this->depositTva();
        $this->assertSame(0, $this->actingAs($this->manager)->getJson('/api/v1/notifications')->json('unread'));

        $this->actingAs($admin)->patchJson('/api/v1/settings', ['settings' => ['notify.deposit' => true]])->assertOk();
        $this->depositTvaAgain();
        $list = $this->actingAs($this->manager)->getJson('/api/v1/notifications')->json();
        $this->assertSame(1, $list['unread']);

        $this->actingAs($this->collaborator)->postJson("/api/v1/notifications/{$list['data'][0]['id']}/read")->assertNotFound();
        $this->actingAs($this->manager)->postJson("/api/v1/notifications/{$list['data'][0]['id']}/read")->assertOk();
        $this->assertSame(0, $this->actingAs($this->manager)->getJson('/api/v1/notifications')->json('unread'));
        $this->actingAs($this->manager)->postJson('/api/v1/notifications/read-all')->assertOk();
    }

    public function test_a_document_of_a_client_without_department_notifies_the_director(): void
    {
        // 02/12/2026 : département de suivi facultatif ; aucun responsable de département ne suit ce client.
        $this->kanga->departments()->detach();
        $director = $this->makeUser(RoleName::Director, ['name' => 'Directrice']);
        $gedManager = $this->makeUser(RoleName::GedManager);

        $this->actingAs($gedManager)->post('/api/v1/documents', [
            'space' => 'client', 'client_id' => $this->kanga->id,
            'document_type_id' => DocumentType::query()->where('code', 'DECL-TVA')->value('id'),
            'exercise' => 2026, 'document_date' => '2026-10-31', 'label' => 'TVA sans département',
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% sans departement\n%%EOF\n")],
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(1, UserNotification::query()->withoutGlobalScopes()->where('user_id', $director->id)->where('kind', 'document.submitted')->count());
        $this->assertSame(0, UserNotification::query()->withoutGlobalScopes()->where('user_id', $this->manager->id)->count());
    }

    private function depositTvaAgain(): void
    {
        $this->actingAs($this->collaborator)->post('/api/v1/documents', [
            'space' => 'client', 'client_id' => $this->kanga->id,
            'document_type_id' => DocumentType::query()->where('code', 'DECL-TVA')->value('id'),
            'exercise' => 2026, 'document_date' => '2026-11-30', 'label' => 'TVA novembre',
            'files' => [UploadedFile::fake()->createWithContent('tva2.pdf', "%PDF-1.4\n% tva novembre\n%%EOF\n")],
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_the_weekly_digest_is_sent_only_when_enabled_and_useful(): void
    {
        $this->depositTva();
        UserNotification::query()->withoutGlobalScopes()->delete();

        $this->artisan('ged:weekly-digest')->assertSuccessful();
        $this->assertSame(0, UserNotification::query()->withoutGlobalScopes()->count());

        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $this->actingAs($admin)->patchJson('/api/v1/settings', ['settings' => ['notify.digest' => true]])->assertOk();
        $this->artisan('ged:weekly-digest')->assertSuccessful();

        $digests = UserNotification::query()->withoutGlobalScopes()->where('kind', 'digest')->get();
        // Responsable du département et Administrateur (valideur à l'échelle de la compagnie) ; pas le collaborateur.
        $this->assertEqualsCanonicalizing([$this->manager->id, $admin->id], $digests->pluck('user_id')->all());
        $this->assertStringContainsString('1 document(s) à valider', $digests->first()->text);
    }

    public function test_global_search_covers_documents_clients_and_folders_of_the_perimeter(): void
    {
        $this->depositTva();
        $ged = $this->makeUser(RoleName::GedManager);

        $all = $this->actingAs($ged)->getJson('/api/v1/search?q=tva')->assertOk()->json();
        $this->assertSame('TVA octobre', $all['documents'][0]['label']);
        $this->assertSame('KANGA DISTRIBUTION', $all['documents'][0]['client']['name']);
        $this->assertContains('01 TVA', array_column($all['folders'], 'name'));

        $this->assertSame(['ATLAS BTP'], array_column($this->actingAs($ged)->getJson('/api/v1/search?q=atlas')->json('clients'), 'name'));
        // Le collaborateur ne voit que les clients de son département.
        $this->assertSame([], $this->actingAs($this->collaborator)->getJson('/api/v1/search?q=atlas')->json('clients'));
        $this->actingAs($ged)->getJson('/api/v1/search?q=t')->assertUnprocessable();
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/search?q=kanga')->assertForbidden();
    }
}
