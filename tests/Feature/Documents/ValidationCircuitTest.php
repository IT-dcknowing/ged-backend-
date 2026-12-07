<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentDecision;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\ValidationCircuit;
use App\Services\Organisation\DocumentValidationService;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Circuits de validation réutilisables (07/12/2026, série 2, point 4) : étapes dans l'ordre,
 * correction avec reprise à l'étape 1, rejet qui arrête le circuit, étape passée quand le déposant
 * en est le seul valideur, repli sur la Direction, historique complet.
 */
class ValidationCircuitTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Client $client;

    private User $collaborator;

    private User $manager;

    private User $director;

    private User $ged;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = $this->client('CLI-0042', 'KANGA DISTRIBUTION', $this->compta);

        $this->collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id, 'name' => 'Yann Gomis']);
        $this->manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->compta->id, 'name' => 'Jean-Baptiste Koffi']);
        $this->director = $this->makeUser(RoleName::Director, ['name' => 'Awa Traoré']);
        $this->ged = $this->makeUser(RoleName::GedManager);
    }

    private function client(string $code, string $name, Department $department): Client
    {
        $client = Client::create(['code' => $code, 'name' => $name, 'is_active' => true]);
        $client->departments()->attach($department->id);
        app(FolderService::class)->createForClient($client);
        app(ExerciseService::class)->open($client, 2026, null);

        return $client;
    }

    /**
     * @param  list<array{label: string, type: string, role?: string}>  $steps
     */
    private function circuit(string $name, array $steps, string $type = 'DECL-TVA'): int
    {
        $id = $this->actingAs($this->ged)->postJson('/api/v1/settings/validation-circuits', ['name' => $name, 'steps' => $steps])
            ->assertCreated()->json('data.id');
        $this->actingAs($this->ged)->patchJson('/api/v1/document-types/'.$this->typeId($type), ['validation_circuit_id' => $id])->assertOk();

        return $id;
    }

    private function twoLevels(): int
    {
        return $this->circuit('Deux niveaux', [
            ['label' => 'Contrôle du département', 'type' => 'department_manager'],
            ['label' => 'Visa de la Direction', 'type' => 'role', 'role' => 'directeur'],
        ]);
    }

    private function typeId(string $code): int
    {
        return (int) DocumentType::query()->where('code', $code)->value('id');
    }

    private function deposit(User $user, ?Client $client = null, string $body = 'tva'): int
    {
        return $this->actingAs($user)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => ($client ?? $this->client)->id,
            'document_type_id' => $this->typeId('DECL-TVA'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA octobre',
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% {$body} ".uniqid()."\n%%EOF\n")],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
    }

    private function act(User $user, int $id, string $action, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/v1/documents/{$id}/{$action}", $body);
    }

    /** Historique dans l'ordre chronologique (l'API le donne du plus récent au plus ancien). */
    private function history(int $id): array
    {
        return collect($this->actingAs($this->director)->getJson("/api/v1/documents/{$id}/decisions")->assertOk()->json('data'))
            ->map(fn (array $d) => $d['action'].($d['step'] !== null ? '@'.$d['step'] : ''))->reverse()->values()->all();
    }

    public function test_circuits_are_managed_in_the_settings_and_linked_to_types(): void
    {
        $index = $this->actingAs($this->ged)->getJson('/api/v1/settings/validation-circuits')->assertOk();
        $this->assertSame([ValidationCircuit::DEFAULT_NAME], array_column($index->json('data'), 'name'));
        $roles = array_column($index->json('roles'), 'name');
        $this->assertContains('directeur', $roles);
        $this->assertContains('resp_dept', $roles);
        $this->assertNotContains('collaborateur', $roles);
        $this->actingAs($this->collaborator)->getJson('/api/v1/settings/validation-circuits')->assertForbidden();

        // Règles : au moins une étape, un rôle qui valide, un nom unique.
        $this->actingAs($this->ged)->postJson('/api/v1/settings/validation-circuits', ['name' => 'Vide', 'steps' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['steps']);
        $this->actingAs($this->ged)->postJson('/api/v1/settings/validation-circuits', ['name' => 'Sans rôle', 'steps' => [['label' => 'Visa', 'type' => 'role']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['steps.0.role']);
        $this->actingAs($this->ged)->postJson('/api/v1/settings/validation-circuits', ['name' => 'Stagiaire', 'steps' => [['label' => 'Visa', 'type' => 'role', 'role' => 'stagiaire']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['steps.0.role']);

        $id = $this->twoLevels();
        $this->actingAs($this->ged)->postJson('/api/v1/settings/validation-circuits', ['name' => 'Deux niveaux', 'steps' => [['label' => 'Visa', 'type' => 'perimeter']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);

        $type = $this->actingAs($this->ged)->getJson('/api/v1/document-types/'.$this->typeId('DECL-TVA'))->assertOk();
        $type->assertJsonPath('data.requires_validation', true)->assertJsonPath('data.validation_circuit_id', $id);

        // Un circuit utilisé ne se supprime pas ; le circuit par défaut jamais.
        $this->actingAs($this->ged)->deleteJson("/api/v1/settings/validation-circuits/{$id}")->assertUnprocessable();
        $default = ValidationCircuit::query()->where('is_default', true)->value('id');
        $this->actingAs($this->ged)->deleteJson("/api/v1/settings/validation-circuits/{$default}")->assertUnprocessable();

        // « Aucun circuit » : le type n'est plus soumis à validation.
        $this->actingAs($this->ged)->patchJson('/api/v1/document-types/'.$this->typeId('DECL-TVA'), ['validation_circuit_id' => null])
            ->assertOk()->assertJsonPath('data.requires_validation', false);
        $this->actingAs($this->ged)->deleteJson("/api/v1/settings/validation-circuits/{$id}")->assertOk();
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::ValidationCircuitDeleted->value)->count());
    }

    public function test_a_document_goes_through_every_step_in_order(): void
    {
        $this->twoLevels();
        $id = $this->deposit($this->collaborator);

        $doc = $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$id}")->assertOk();
        $doc->assertJsonPath('data.status', 'attente')->assertJsonPath('data.validation.step', 1)
            ->assertJsonPath('data.validation.steps', ['Contrôle du département', 'Visa de la Direction']);

        // Étape 1 : le responsable du département, pas la Direction.
        $this->act($this->director, $id, 'approve')->assertForbidden();
        $this->act($this->manager, $id, 'take')->assertOk()->assertJsonPath('data.status', 'verification');
        $this->act($this->manager, $id, 'approve')->assertOk()
            ->assertJsonPath('data.status', 'attente')->assertJsonPath('data.validation.step', 2)
            ->assertJsonPath('data.validation.step_label', 'Visa de la Direction');
        $this->assertTrue(UserNotification::query()->where('user_id', $this->director->id)->where('kind', 'document.submitted')->exists());

        // Étape 2 : la Direction ; le responsable n'y a plus la main.
        $this->act($this->manager, $id, 'approve')->assertForbidden();
        $this->assertSame(0, $this->actingAs($this->manager)->getJson('/api/v1/validations/summary')->json('count'));
        $this->assertSame(1, $this->actingAs($this->director)->getJson('/api/v1/validations/summary')->json('count'));
        $this->act($this->director, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'valide');

        $this->assertSame(['soumission', 'prise_en_charge@1', 'etape_validee@1', 'validation@2'], $this->history($id));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentStepApproved->value)->count());
        // Le responsable retrouve le document dans ses validés (il a statué dessus).
        $this->assertSame(1, $this->actingAs($this->manager)->getJson('/api/v1/validations?tab=valide')->json('meta.total'));
    }

    public function test_a_correction_sends_the_document_back_and_restarts_at_step_one(): void
    {
        $this->twoLevels();
        $id = $this->deposit($this->collaborator);
        $this->act($this->manager, $id, 'approve')->assertOk();

        $this->act($this->director, $id, 'correction', ['reason' => 'court'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->act($this->director, $id, 'correction', ['reason' => 'Montant de TVA à reprendre sur la ligne 3.'])->assertOk()
            ->assertJsonPath('data.status', 'correction')->assertJsonPath('data.status_label', 'À corriger')
            ->assertJsonPath('data.validation.reject_reason', 'Montant de TVA à reprendre sur la ligne 3.');
        $this->assertTrue(UserNotification::query()->where('user_id', $this->collaborator->id)->where('kind', 'document.correction')->exists());

        // Le document ne continue pas : plus personne ne peut l'approuver.
        $this->act($this->director, $id, 'approve')->assertForbidden();
        $this->act($this->manager, $id, 'approve')->assertForbidden();
        $mine = $this->actingAs($this->collaborator)->getJson('/api/v1/validations?tab=correction')->assertOk();
        $this->assertSame($id, $mine->json('data.0.id'));

        // Corrigé et soumis de nouveau : reprise à l'étape 1.
        $this->act($this->collaborator, $id, 'submit')->assertOk()
            ->assertJsonPath('data.status', 'attente')->assertJsonPath('data.validation.step', 1);
        $this->act($this->director, $id, 'approve')->assertForbidden();
        $this->act($this->manager, $id, 'approve')->assertOk()->assertJsonPath('data.validation.step', 2);

        $this->assertSame(['soumission', 'etape_validee@1', 'correction@2', 'soumission', 'etape_validee@1'], $this->history($id));
    }

    public function test_a_rejection_stops_the_circuit(): void
    {
        $this->twoLevels();
        $id = $this->deposit($this->collaborator);

        $this->act($this->manager, $id, 'reject', ['reason' => 'Ce document ne concerne pas ce client.'])->assertOk()
            ->assertJsonPath('data.status', 'rejete');
        $this->act($this->director, $id, 'approve')->assertForbidden();
        $this->assertSame(Document::STATUS_REJECTED, Document::query()->find($id)->status);
        $this->assertSame(['soumission', 'rejet@1'], $this->history($id));
    }

    public function test_nobody_validates_their_own_deposit_a_step_is_skipped_or_goes_to_the_direction(): void
    {
        $this->twoLevels();

        // Le responsable dépose : l'étape « responsable du département » est passée (tracée).
        $id = $this->deposit($this->manager);
        $this->actingAs($this->manager)->getJson("/api/v1/documents/{$id}")->assertJsonPath('data.validation.step', 2);
        $this->act($this->director, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'valide');
        $this->assertSame(['soumission', 'etape_passee@1', 'validation@2'], $this->history($id));

        // Circuit d'une seule étape passée : la Direction valide quand même.
        $this->circuit('Département seul', [['label' => 'Contrôle', 'type' => 'department_manager']]);
        $alone = $this->deposit($this->manager, body: 'seul');
        $this->actingAs($this->manager)->getJson("/api/v1/documents/{$alone}")->assertJsonPath('data.validation.step_fallback', true);
        $this->act($this->manager, $alone, 'approve')->assertForbidden();
        $this->act($this->director, $alone, 'approve')->assertOk()->assertJsonPath('data.status', 'valide');
    }

    public function test_a_step_without_any_approver_falls_back_to_the_direction(): void
    {
        $social = Department::create(['code' => 'DEP-02', 'name' => 'Social', 'is_active' => true]);
        $other = $this->client('CLI-0050', 'SOTRA', $social);
        $colleague = $this->makeUser(RoleName::Collaborator, ['department_id' => $social->id]);
        $this->circuit('Département seul', [['label' => 'Contrôle', 'type' => 'department_manager']]);

        // Le département Social n'a pas de responsable : la Direction prend le relais.
        $id = $this->deposit($colleague, $other);
        $this->actingAs($colleague)->getJson("/api/v1/documents/{$id}")->assertJsonPath('data.validation.step_fallback', true);
        $this->act($this->manager, $id, 'approve')->assertForbidden();
        $this->act($this->director, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'valide');
    }

    public function test_a_submission_nobody_else_can_validate_is_refused(): void
    {
        // Sans directeur actif, le responsable est le seul valideur : son propre dépôt n'en aurait aucun.
        $this->director->forceFill(['is_active' => false])->save();
        Storage::fake('local');

        $this->actingAs($this->manager)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => $this->typeId('DECL-TVA'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA octobre',
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', '%PDF-1.4
% seul
%%EOF
')],
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', DocumentValidationService::NO_APPROVER);
        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('documents'));

        // Brouillon : le dépôt passe, la soumission est refusée et le document reste en brouillon.
        $id = $this->actingAs($this->manager)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => $this->typeId('DECL-TVA'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA octobre',
            'submit' => false,
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', '%PDF-1.4
% brouillon
%%EOF
')],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
        $this->act($this->manager, $id, 'submit')->assertUnprocessable()->assertJsonPath('errors.status.0', DocumentValidationService::NO_APPROVER);
        $this->assertSame(Document::STATUS_DRAFT, Document::query()->find($id)->status);
        $this->assertSame(0, DocumentDecision::query()->where('document_id', $id)->count());

        // Dès qu'un autre valideur existe, la soumission passe.
        $this->director->forceFill(['is_active' => true])->save();
        $this->act($this->manager, $id, 'submit')->assertOk()->assertJsonPath('data.status', Document::STATUS_PENDING);
    }

    public function test_documents_left_without_approver_are_reported_to_administrators(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin, ['name' => 'Constant Keyman']);
        $id = $this->deposit($admin);

        $this->actingAs($admin)->getJson('/api/v1/validations')->assertOk()->assertJsonPath('meta.blocked.count', 0);

        // Les seuls valideurs possibles quittent l'organisation : personne d'autre que le déposant.
        $this->manager->forceFill(['is_active' => false])->save();
        $this->director->forceFill(['is_active' => false])->save();

        $this->actingAs($admin)->getJson('/api/v1/validations')->assertOk()
            ->assertJsonPath('meta.blocked.count', 1)
            ->assertJsonPath('meta.blocked.documents.0.id', $id)
            ->assertJsonPath('meta.blocked.documents.0.depositor', 'Constant Keyman');
        $alerts = array_column($this->actingAs($admin)->getJson('/api/v1/dashboard')->assertOk()->json('data.alerts'), 'message');
        $this->assertContains('1 document(s) en attente que personne ne peut valider : désignez un valideur.', $alerts);

        // Réservé aux administrateurs.
        $this->actingAs($this->collaborator)->getJson('/api/v1/validations')->assertOk()->assertJsonPath('meta.blocked', null);

        // Une nouvelle version le soumettrait de nouveau sans valideur : refusée.
        $this->actingAs($admin)->post("/api/v1/documents/{$id}/versions", [
            'file' => UploadedFile::fake()->createWithContent('tva.pdf', '%PDF-1.4
% v2
%%EOF
'),
            'note' => 'Montant corrigé',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('errors.status.0', DocumentValidationService::NO_APPROVER);
        $this->assertSame(1, Document::query()->find($id)->versions_count);

        // Un directeur est nommé : le document est de nouveau validable, l'alerte disparaît.
        $this->director->forceFill(['is_active' => true])->save();
        $this->actingAs($admin)->getJson('/api/v1/validations')->assertJsonPath('meta.blocked.count', 0);
        $this->act($this->director, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'valide');
    }

    public function test_a_document_in_progress_keeps_the_circuit_copied_at_submission(): void
    {
        $circuit = $this->twoLevels();
        $id = $this->deposit($this->collaborator);

        $this->actingAs($this->ged)->putJson("/api/v1/settings/validation-circuits/{$circuit}", [
            'name' => 'Deux niveaux', 'steps' => [['label' => 'Visa unique', 'type' => 'perimeter']],
        ])->assertOk();

        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$id}")
            ->assertJsonPath('data.validation.steps', ['Contrôle du département', 'Visa de la Direction']);
        $this->act($this->manager, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'attente');

        // Les prochains dépôts suivent le circuit modifié.
        $next = $this->deposit($this->collaborator, body: 'suivant');
        $this->actingAs($this->collaborator)->getJson("/api/v1/documents/{$next}")->assertJsonPath('data.validation.steps', ['Visa unique']);
    }
}
