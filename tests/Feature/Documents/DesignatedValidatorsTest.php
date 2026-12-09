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
use App\Models\UserNotification;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Valideurs choisis au dépôt (09/12/2026) : facultatif ; ils remplacent la première étape du
 * circuit et l'un d'eux suffit ; seuls des comptes qui peuvent valider le document sont acceptés.
 */
class DesignatedValidatorsTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Client $client;

    private User $collaborator;

    private User $manager;

    private User $director;

    private User $secondDirector;

    private User $otherManager;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $juridique = Department::create(['code' => 'DEP-02', 'name' => 'Juridique', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->client->departments()->attach($compta->id);
        app(FolderService::class)->createForClient($this->client);
        app(ExerciseService::class)->open($this->client, 2026, null);

        $this->collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $compta->id, 'name' => 'Yann Gomis']);
        $this->colleague = $this->makeUser(RoleName::Collaborator, ['department_id' => $compta->id, 'name' => 'Fatou Bamba']);
        $this->manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $compta->id, 'name' => 'Jean-Baptiste Koffi']);
        $this->otherManager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $juridique->id, 'name' => 'Paul Aka']);
        $this->director = $this->makeUser(RoleName::Director, ['name' => 'Awa Traoré']);
        $this->secondDirector = $this->makeUser(RoleName::Director, ['name' => 'Marc Yao']);
    }

    private function deposit(array $validators = [], int $expected = 201): TestResponse
    {
        return $this->actingAs($this->collaborator)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => (int) DocumentType::query()->where('code', 'DECL-TVA')->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA octobre',
            'files' => [UploadedFile::fake()->createWithContent('tva.pdf', "%PDF-1.4\n% ".uniqid()."\n%%EOF\n")],
            'validators' => $validators,
        ], ['Accept' => 'application/json'])->assertStatus($expected);
    }

    private function act(User $user, int $id, string $action, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/v1/documents/{$id}/{$action}", $body);
    }

    public function test_the_depositor_sees_who_can_validate_a_document_of_the_folder(): void
    {
        $folderId = $this->deposit()->json('folder_id');

        $names = collect($this->actingAs($this->collaborator)->getJson('/api/v1/documents/validators?folder_id='.$folderId)
            ->assertOk()->json('data'))->pluck('name')->all();

        // Droit de valider et accès au dossier : ni le déposant, ni un collaborateur, ni le responsable d'un autre département.
        $this->assertSame(['Awa Traoré', 'Jean-Baptiste Koffi', 'Marc Yao'], array_values(array_intersect($names, ['Awa Traoré', 'Jean-Baptiste Koffi', 'Marc Yao', 'Paul Aka', 'Yann Gomis', 'Fatou Bamba'])));
        $this->assertNotContains('Paul Aka', $names);
        $this->assertNotContains('Yann Gomis', $names);
        $this->assertNotContains('Fatou Bamba', $names);

        // Dossier hors du périmètre du compte : introuvable.
        $this->actingAs($this->otherManager)->getJson('/api/v1/documents/validators?folder_id='.$folderId)->assertNotFound();
    }

    public function test_only_the_chosen_validators_are_notified_and_one_of_them_is_enough(): void
    {
        $id = $this->deposit([$this->secondDirector->id])
            ->assertJsonPath('data.0.validation.step_label', 'Valideurs désignés : Marc Yao')
            ->json('data.0.id');

        $this->assertSame([$this->secondDirector->id], Document::query()->findOrFail($id)->designated_validators);
        $this->assertTrue(UserNotification::query()->where('user_id', $this->secondDirector->id)->where('kind', 'document.submitted')->exists());
        $this->assertFalse(UserNotification::query()->where('user_id', $this->manager->id)->where('kind', 'document.submitted')->exists());
        $this->assertFalse(UserNotification::query()->where('user_id', $this->director->id)->where('kind', 'document.submitted')->exists());

        // Les autres valideurs du périmètre ne valident pas ce document ; le valideur choisi, oui.
        $this->assertSame(0, $this->actingAs($this->manager)->getJson('/api/v1/validations/summary')->json('count'));
        $this->assertSame(1, $this->actingAs($this->secondDirector)->getJson('/api/v1/validations/summary')->json('count'));
        $this->act($this->manager, $id, 'approve')->assertForbidden();
        $this->act($this->director, $id, 'approve')->assertForbidden();
        $this->act($this->secondDirector, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'valide');

        $log = AuditLog::query()->where('event', AuditEvent::DocumentDeposited->value)->latest('id')->firstOrFail();
        $this->assertSame([$this->secondDirector->id], $log->details['validators']);
    }

    public function test_the_choice_replaces_the_first_step_only_and_survives_a_correction(): void
    {
        $circuit = $this->actingAs($this->makeUser(RoleName::GedManager))->postJson('/api/v1/settings/validation-circuits', [
            'name' => 'Deux niveaux',
            'steps' => [
                ['label' => 'Contrôle du département', 'type' => 'department_manager'],
                ['label' => 'Visa de la Direction', 'type' => 'role', 'role' => 'directeur'],
            ],
        ])->assertCreated()->json('data.id');
        DocumentType::query()->where('code', 'DECL-TVA')->update(['validation_circuit_id' => $circuit]);

        $id = $this->deposit([$this->secondDirector->id, $this->manager->id])
            ->assertJsonPath('data.0.validation.steps', ['Valideurs désignés : Jean-Baptiste Koffi, Marc Yao', 'Visa de la Direction'])
            ->json('data.0.id');

        // Étape 1 : l'un des deux suffit ; étape 2 inchangée (Directeurs).
        $this->act($this->manager, $id, 'approve')->assertOk()->assertJsonPath('data.validation.step', 2);
        $this->act($this->director, $id, 'correction', ['reason' => 'Montant de TVA à reprendre sur la ligne 3.'])->assertOk();

        // Soumis de nouveau : retour aux valideurs choisis.
        $this->act($this->collaborator, $id, 'submit')->assertOk()->assertJsonPath('data.validation.step', 1)
            ->assertJsonPath('data.validation.step_label', 'Valideurs désignés : Jean-Baptiste Koffi, Marc Yao');
        $this->act($this->director, $id, 'approve')->assertForbidden();
        $this->act($this->secondDirector, $id, 'approve')->assertOk()->assertJsonPath('data.validation.step', 2);
    }

    public function test_a_validator_who_cannot_validate_the_document_is_refused_and_nothing_is_stored(): void
    {
        $this->deposit([$this->collaborator->id], 422)->assertJsonValidationErrors(['validators' => 'propre dépôt']);
        $this->deposit([$this->colleague->id], 422)->assertJsonValidationErrors(['validators' => 'Fatou Bamba ne peut pas valider']);
        $this->deposit([$this->otherManager->id], 422)->assertJsonValidationErrors(['validators' => 'Paul Aka ne peut pas valider']);
        $this->deposit(range(1, 11), 422)->assertJsonValidationErrors(['validators']);

        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('documents'));
    }

    public function test_a_chosen_validator_who_loses_the_right_hands_over_to_the_direction(): void
    {
        // Brouillon puis désactivation du valideur choisi : à la soumission, la Direction prend le relais.
        $draft = $this->actingAs($this->collaborator)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => (int) DocumentType::query()->where('code', 'DECL-TVA')->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-10-31',
            'label' => 'TVA novembre',
            'files' => [UploadedFile::fake()->createWithContent('tva-11.pdf', "%PDF-1.4\n% ".uniqid()."\n%%EOF\n")],
            'validators' => [$this->manager->id],
            'submit' => '0',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.0.status', 'brouillon')->json('data.0.id');

        $this->manager->forceFill(['is_active' => false])->save();
        $this->act($this->collaborator, $draft, 'submit')->assertOk()->assertJsonPath('data.validation.step_fallback', true);
        $this->act($this->director, $draft, 'approve')->assertOk();
    }
}
