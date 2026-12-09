<?php

namespace Tests\Feature\Security;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AccessGrant;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use App\Services\Security\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Audit de sécurité du 09/12/2026, lot 1 : autorité des administrateurs délégués, adresse e-mail
 * des administrateurs, accès en consultation seule, journal des espaces restreints, fuite
 * d'information entre compagnies et accès que l'on s'ouvre à soi-même.
 */
class SecurityAuditAuthorizationTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private User $admin;

    private Department $compta;

    private Department $social;

    private Client $kanga;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');
        Notification::fake();

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $this->social = Department::create(['code' => 'DEP-02', 'name' => 'Social', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->kanga = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->kanga->departments()->attach($this->compta->id);
        app(FolderService::class)->createForClient($this->kanga);
        app(ExerciseService::class)->open($this->kanga, 2026, null);

        $this->admin = $this->makeUser(RoleName::CompanyAdmin);
    }

    private function folder(string $key): Folder
    {
        return Folder::query()->where('client_id', $this->kanga->id)->where('model_key', $key)->firstOrFail();
    }

    private function grant(User $user, string $type, int $target, string $mode): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/access-grants', [
            'user_id' => $user->id, 'type' => $type, 'target_id' => $target, 'mode' => $mode,
        ])->assertCreated();
    }

    private function delegate(RoleName $role, string ...$permissions): User
    {
        $user = $this->makeUser($role, ['department_id' => $this->compta->id]);
        $user->givePermissionTo($permissions);

        return $user->fresh();
    }

    // --- Autorité des comptes délégués -------------------------------------------------------

    public function test_a_delegated_account_manager_cannot_create_an_account_more_powerful_than_itself(): void
    {
        $delegate = $this->delegate(RoleName::Collaborator, 'users.manage');
        $payload = ['name' => 'Pirate', 'email' => 'pirate@exemple.test', 'department_id' => $this->compta->id];

        $this->actingAs($delegate)->postJson('/api/v1/admin/users', $payload + ['role' => RoleName::CompanyAdmin->value])
            ->assertUnprocessable()->assertJsonValidationErrors(['role' => 'droits que vous n\'avez pas']);
        $this->actingAs($delegate)->postJson('/api/v1/admin/users', $payload + ['role' => RoleName::GedManager->value])
            ->assertUnprocessable()->assertJsonValidationErrors(['role']);
        $this->assertDatabaseMissing('users', ['email' => 'pirate@exemple.test']);

        // Le même compte crée sans difficulté un compte du même groupe que lui.
        $this->actingAs($delegate)->postJson('/api/v1/admin/users', $payload + ['role' => RoleName::Collaborator->value])
            ->assertCreated();
    }

    public function test_a_delegated_account_manager_cannot_take_over_an_administrator(): void
    {
        $delegate = $this->delegate(RoleName::Collaborator, 'users.manage');
        $other = $this->makeUser(RoleName::CompanyAdmin, ['email' => 'autre.admin@exemple.test']);

        $this->actingAs($delegate)->patchJson("/api/v1/admin/users/{$other->id}", ['email' => 'pirate@exemple.test'])
            ->assertUnprocessable()->assertJsonValidationErrors(['user']);
        $this->actingAs($delegate)->postJson("/api/v1/admin/users/{$other->id}/reset-password")
            ->assertUnprocessable()->assertJsonValidationErrors(['user']);
        $this->actingAs($delegate)->postJson("/api/v1/admin/users/{$other->id}/deactivate")
            ->assertUnprocessable()->assertJsonValidationErrors(['user']);

        $this->assertSame('autre.admin@exemple.test', $other->fresh()->email);
        $this->assertTrue($other->fresh()->is_active);
    }

    public function test_a_delegated_rights_manager_grants_only_rights_it_holds(): void
    {
        $delegate = $this->delegate(RoleName::Collaborator, 'habilitations.manage');
        $colleague = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);

        $this->actingAs($delegate)->putJson("/api/v1/admin/users/{$colleague->id}/permissions", ['permissions' => ['users.manage']])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions']);
        $this->actingAs($delegate)->putJson('/api/v1/admin/roles/'.Role::findByName(RoleName::Collaborator->value, 'web')->id.'/organisation', [
            'permissions' => ['documents.upload', 'users.manage'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['permissions']);

        $this->assertFalse($colleague->fresh()->hasPermissionTo('users.manage'));
    }

    // --- Adresse e-mail des comptes ----------------------------------------------------------

    public function test_only_the_super_administrator_changes_the_email_of_a_company_administrator(): void
    {
        $other = $this->makeUser(RoleName::CompanyAdmin, ['email' => 'autre.admin@exemple.test']);

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/users/{$other->id}", ['email' => 'nouvelle@exemple.test'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email' => 'Super Administrateur']);
        $this->assertSame('autre.admin@exemple.test', $other->fresh()->email);
    }

    public function test_an_email_change_warns_the_previous_address_and_closes_the_sessions(): void
    {
        $collaborator = $this->makeUser(RoleName::Collaborator, ['email' => 'ancienne@exemple.test', 'department_id' => $this->compta->id]);
        $this->insertSession($collaborator, 'session-collaborateur');

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/users/{$collaborator->id}", ['email' => 'nouvelle@exemple.test'])
            ->assertOk();
        app()->terminate();

        $this->assertSame('nouvelle@exemple.test', $collaborator->fresh()->email);
        $this->assertSame(0, $this->sessionCount($collaborator));
        Notification::assertSentOnDemand(EmailChangedNotification::class, function ($notification, $channels, AnonymousNotifiable $notifiable) {
            return $notifiable->routes['mail'] === 'ancienne@exemple.test';
        });
        $this->assertSame('no••••••@exemple.test', EmailChangedNotification::mask('nouvelle@exemple.test'));
    }

    // --- Consultation seule ------------------------------------------------------------------

    public function test_a_read_only_grant_does_not_allow_renaming_moving_or_deleting_a_folder(): void
    {
        $free = app(FolderService::class)->create($this->folder('ex/pc/ach'), 'Pièces sensibles', $this->admin);
        $target = app(FolderService::class)->create($this->folder('ex/pc/ach'), 'Destination', $this->admin);
        // Responsable du département Social : il crée des dossiers, mais KANGA suit la Comptabilité.
        $manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->social->id]);
        $this->grant($manager, AccessGrant::TYPE_CLIENT, $this->kanga->id, AccessGrant::MODE_READ);

        $this->actingAs($manager)->getJson("/api/v1/folders/{$free->id}")->assertOk();
        $this->actingAs($manager)->patchJson("/api/v1/folders/{$free->id}", ['name' => 'Renommé'])->assertForbidden();
        $this->actingAs($manager)->postJson("/api/v1/folders/{$free->id}/move", ['destination_id' => $target->id])->assertForbidden();
        $this->actingAs($manager)->deleteJson("/api/v1/folders/{$target->id}")->assertForbidden();
        $this->actingAs($manager)->postJson('/api/v1/folders', ['parent_id' => $free->id, 'name' => 'Nouveau'])->assertForbidden();
        $this->assertSame('Pièces sensibles', $free->fresh()->name);
    }

    public function test_a_deposit_grant_still_allows_managing_folders(): void
    {
        $free = app(FolderService::class)->create($this->folder('ex/pc/ach'), 'Pièces sensibles', $this->admin);
        $manager = $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->social->id]);
        $this->grant($manager, AccessGrant::TYPE_CLIENT, $this->kanga->id, AccessGrant::MODE_DEPOSIT);

        $this->actingAs($manager)->patchJson("/api/v1/folders/{$free->id}", ['name' => 'Renommé'])->assertOk();
    }

    public function test_a_read_only_grant_does_not_allow_sharing_or_editing_a_document(): void
    {
        $this->actingAs($this->admin)->post('/api/v1/documents', [
            'space' => 'client', 'client_id' => $this->kanga->id,
            'document_type_id' => DocumentType::query()->where('code', 'FACT-ACH')->value('id'),
            'exercise' => 2026, 'document_date' => '2026-03-15', 'label' => 'Facture sensible',
            'files' => [UploadedFile::fake()->createWithContent('p.pdf', "%PDF-1.4\n% ".uniqid()."\n%%EOF\n")],
        ], ['Accept' => 'application/json'])->assertCreated();
        $document = Document::query()->latest('id')->firstOrFail();

        $reader = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->social->id]);
        $colleague = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->social->id]);
        $this->grant($reader, AccessGrant::TYPE_CLIENT, $this->kanga->id, AccessGrant::MODE_READ);

        $this->actingAs($reader)->getJson("/api/v1/documents/{$document->id}")->assertOk();
        $this->actingAs($reader)->postJson("/api/v1/documents/{$document->id}/shares", ['user_ids' => [$colleague->id]])->assertForbidden();
        $this->actingAs($reader)->patchJson("/api/v1/documents/{$document->id}", ['label' => 'Modifié'])->assertForbidden();
        $this->assertDatabaseMissing('document_shares', ['document_id' => $document->id, 'user_id' => $colleague->id]);
    }

    // --- Journal d'activité ------------------------------------------------------------------

    public function test_the_journal_hides_documents_of_spaces_the_reader_cannot_open(): void
    {
        $hr = Folder::query()->where('space', 'cabinet')->where('model_key', 'cab/rh')->sole();
        $ged = $this->makeUser(RoleName::GedManager);
        app(AuditLogger::class)->log(AuditEvent::DocumentDeposited, true, details: [
            'document' => ['id' => 99, 'name' => 'Licenciement-Kone.pdf', 'folder_id' => $hr->id],
            'folder' => $hr->auditReference(),
            'reason' => 'Faute grave',
        ], actor: $ged);

        // Ni l'Administrateur de compagnie ni le Responsable GED n'ont l'espace RH.
        foreach ([$this->admin, $ged] as $reader) {
            $entry = collect($this->actingAs($reader)->getJson('/api/v1/admin/audit-logs')->assertOk()->json('data'))
                ->firstWhere('event.key', AuditEvent::DocumentDeposited->value);
            $this->assertSame('Élément confidentiel', $entry['target']);
            $this->assertStringNotContainsString('Licenciement', json_encode($entry));
            $this->assertStringNotContainsString('Faute grave', json_encode($entry));
        }

        $csv = $this->actingAs($this->admin)->get('/api/v1/admin/audit-logs/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Licenciement', $csv);

        // Le Directeur (espace RH) voit l'entrée complète.
        $director = $this->makeUser(RoleName::Director);
        $entry = collect($this->actingAs($director)->getJson('/api/v1/admin/audit-logs')->assertOk()->json('data'))
            ->firstWhere('event.key', AuditEvent::DocumentDeposited->value);
        $this->assertStringContainsString('Licenciement', json_encode($entry));
    }

    // --- Compagnies et accès -----------------------------------------------------------------

    public function test_a_department_manager_from_another_company_is_reported_as_unknown(): void
    {
        $other = Company::create(['code' => 'AUT', 'name' => 'Autre compagnie', 'slug' => 'autre', 'is_active' => true]);
        $foreign = $this->makeUser(RoleName::DepartmentManager, ['company_id' => $other->id]);

        $this->actingAs($this->admin)->patchJson("/api/v1/departments/{$this->compta->id}", ['manager_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['manager_id' => 'n\'existe pas']);
    }

    public function test_nobody_opens_an_access_for_themselves(): void
    {
        $delegate = $this->delegate(RoleName::Collaborator, 'access-grants.manage');

        $this->actingAs($delegate)->postJson('/api/v1/admin/access-grants', [
            'user_id' => $delegate->id, 'type' => AccessGrant::TYPE_CLIENT, 'target_id' => $this->kanga->id, 'mode' => AccessGrant::MODE_DEPOSIT,
        ])->assertUnprocessable()->assertJsonValidationErrors(['user_id' => 'vous-même']);
    }
}
