<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Validations (maquette : vValidations, décisions du 30/11/2026) : brouillon, en attente,
 * prise en charge, validé, rejeté avec motif, nouvelle version qui repasse en attente,
 * périmètre des valideurs, aucun valideur pour son propre dépôt.
 */
class DocumentValidationTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Department $social;

    private Client $client;

    private User $collaborator;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $this->social = Department::create(['code' => 'DEP-02', 'name' => 'Social', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->client->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($this->client);
        app(ExerciseService::class)->open($this->client, 2026, null);

        $this->collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id, 'name' => 'Yann Gomis']);
        $this->manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->compta->id, 'name' => 'Jean-Baptiste Koffi']);
    }

    private function deposit(User $user, string $type = 'DECL-TVA', ?bool $submit = null, string $body = 'tva'): int
    {
        $payload = [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA octobre',
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% {$body}\n%%EOF\n")],
        ];
        if ($submit !== null) {
            $payload['submit'] = $submit ? '1' : '0';
        }

        return $this->actingAs($user)->post('/api/v1/documents', $payload, ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
    }

    private function act(User $user, int $id, string $action, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/v1/documents/{$id}/{$action}", $body);
    }

    public function test_the_type_decides_whether_a_deposit_enters_the_workflow(): void
    {
        $pending = $this->deposit($this->collaborator);
        $draft = $this->deposit($this->collaborator, submit: false, body: 'brouillon');
        $direct = $this->deposit($this->collaborator, 'FACT-ACH', body: 'facture');

        $this->assertSame('attente', Document::query()->find($pending)->status);
        $this->assertSame('brouillon', Document::query()->find($draft)->status);
        $this->assertSame('depose', Document::query()->find($direct)->status);

        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$pending}")
            ->assertJsonPath('data.status_label', 'En attente')
            ->assertJsonPath('data.validation.own_deposit', true);
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$direct}")->assertJsonPath('data.validation', null);
        $this->assertSame(['soumission'], array_column($this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$pending}/decisions")->json('data'), 'action'));
    }

    public function test_only_its_depositor_submits_a_draft(): void
    {
        $draft = $this->deposit($this->collaborator, submit: false);
        $colleague = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);

        $this->act($colleague, $draft, 'submit')->assertForbidden();
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$draft}")->assertJsonPath('data.can.submit', true);
        $this->act($this->collaborator, $draft, 'submit')->assertOk()->assertJsonPath('data.status', 'attente');
        $this->act($this->collaborator, $draft, 'submit')->assertForbidden();
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentSubmitted->value)->count());
    }

    public function test_the_department_manager_takes_in_charge_then_approves(): void
    {
        $id = $this->deposit($this->collaborator);

        $this->act($this->manager, $id, 'take')->assertOk()
            ->assertJsonPath('data.status', 'verification')
            ->assertJsonPath('data.validation.validator', 'Jean-Baptiste Koffi');
        $this->act($this->manager, $id, 'take')->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->act($this->manager, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'valide')->assertJsonPath('data.can.validate', false);

        $decisions = $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$id}/decisions")->json('data');
        $this->assertSame(['validation', 'prise_en_charge', 'soumission'], array_column($decisions, 'action'));
        $this->assertSame('Jean-Baptiste Koffi', $decisions[0]['user']);
        $log = AuditLog::query()->where('event', AuditEvent::DocumentApproved->value)->sole();
        $this->assertSame('En cours de vérification', $log->details['from']);
        $this->assertSame('Validé', $log->details['to']);
    }

    public function test_a_rejection_needs_a_reason_and_a_new_version_goes_back_to_pending(): void
    {
        $id = $this->deposit($this->collaborator);

        $this->act($this->manager, $id, 'reject', ['reason' => 'Illisible'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->act($this->manager, $id, 'reject', ['reason' => 'Annexes manquantes, merci de compléter.'])->assertOk()
            ->assertJsonPath('data.status', 'rejete')
            ->assertJsonPath('data.validation.reject_reason', 'Annexes manquantes, merci de compléter.');

        $this->actingAs($this->collaborator)->post("/api/v1/documents/{$id}/versions", [
            'file' => UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% tva corrigee\n%%EOF\n"),
            'note' => 'Annexes ajoutées',
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.status', 'attente')
            ->assertJsonPath('data.validation.reject_reason', null);

        $decisions = $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$id}/decisions")->json('data');
        $this->assertSame(['soumission', 'rejet', 'soumission'], array_column($decisions, 'action'));
        $this->assertSame(2, $decisions[0]['version']);
        $this->assertSame('Annexes manquantes, merci de compléter.', $decisions[1]['reason']);
    }

    public function test_a_new_version_of_an_approved_document_is_reviewed_again(): void
    {
        $id = $this->deposit($this->collaborator);
        $this->act($this->manager, $id, 'approve')->assertOk();

        $this->actingAs($this->collaborator)->post("/api/v1/documents/{$id}/versions", [
            'file' => UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% tva v2\n%%EOF\n"),
            'note' => 'Correction du montant',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'attente');
    }

    public function test_validators_are_limited_to_their_perimeter_and_never_validate_their_own_deposit(): void
    {
        $id = $this->deposit($this->collaborator);
        // Un directeur existe : le dépôt du responsable a un autre valideur que lui.
        $director = $this->makeUser(RoleName::Director);
        $own = $this->deposit($this->manager, body: 'depot du responsable');

        $otherManager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->social->id]);
        $this->act($otherManager, $id, 'approve')->assertForbidden();
        $this->act($this->makeUser(RoleName::GedManager), $id, 'approve')->assertForbidden();
        $this->act($this->collaborator, $id, 'approve')->assertForbidden();

        $this->act($this->manager, $own, 'approve')->assertForbidden();
        $this->actingAs($this->manager)->getJson("/api/v1/documents/{$own}")->assertJsonPath('data.can.validate', false);
        $this->act($director, $own, 'approve')->assertOk();
        $this->act($this->makeUser(RoleName::CompanyAdmin), $id, 'take')->assertOk();
    }

    public function test_only_cabinet_wide_validators_validate_in_the_cabinet_space(): void
    {
        DocumentType::query()->where('code', 'COM')->update(['requires_validation' => true]);
        $ged = $this->makeUser(RoleName::GedManager);
        $director = $this->makeUser(RoleName::Director);
        $id = $this->actingAs($ged)->post('/api/v1/documents', [
            'space' => 'cabinet',
            'document_type_id' => DocumentType::query()->where('code', 'COM')->value('id'),
            'document_date' => '2026-11-03',
            'label' => 'Proposition',
            'files' => [UploadedFile::fake()->createWithContent('p.pdf', "%PDF-1.4\n% proposition\n%%EOF\n")],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');

        $this->act($this->manager, $id, 'approve')->assertForbidden();
        $this->act($director, $id, 'approve')->assertOk();
    }

    public function test_the_lists_follow_the_role(): void
    {
        $pending = $this->deposit($this->collaborator);
        $rejected = $this->deposit($this->collaborator, body: 'a rejeter');
        $this->deposit($this->collaborator, submit: false, body: 'brouillon');
        $this->act($this->manager, $rejected, 'reject', ['reason' => 'Pièce illisible, merci de rescanner.'])->assertOk();

        $validator = $this->actingAs($this->manager)->getJson('/api/v1/validations')->assertOk();
        $validator->assertJsonPath('meta.mode', 'validator')->assertJsonPath('meta.tab', 'attente');
        $this->assertSame(['attente' => 1, 'verification' => 0, 'valide' => 0, 'correction' => 0, 'rejete' => 1, 'brouillon' => 0], $validator->json('meta.counts'));
        $this->assertSame($pending, $validator->json('data.0.id'));
        $this->assertSame(['Comptabilité'], $validator->json('data.0.client.departments'));
        $this->assertSame(['count' => 1, 'mode' => 'validator'], $this->actingAs($this->manager)->getJson('/api/v1/validations/summary')->json());

        $mine = $this->actingAs($this->collaborator)->getJson('/api/v1/validations')->assertOk();
        $mine->assertJsonPath('meta.mode', 'depositor')->assertJsonPath('meta.tab', 'mes');
        $this->assertSame(1, $mine->json('meta.counts.brouillon'));
        $this->assertSame(1, $mine->json('meta.counts.rejete'));
        $this->assertSame(2, $this->actingAs($this->collaborator)->getJson('/api/v1/validations/summary')->json('count'));

        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/validations')->assertForbidden();
        $this->actingAs($this->collaborator)->getJson('/api/v1/validations?tab=inconnu')->assertUnprocessable();
    }
}
