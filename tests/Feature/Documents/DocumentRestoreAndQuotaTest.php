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
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Étape 2 : restauration d'une ancienne version (B3) et quota de stockage par compagnie (B4).
 */
class DocumentRestoreAndQuotaTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private const GB = 1024 * 1024 * 1024;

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

    private function content(string $body): string
    {
        return "%PDF-1.4\n% {$body}\n".str_repeat("ligne {$body}\n", 30)."%%EOF\n";
    }

    private function depositResponse(string $body, string $type = 'FACT-ACH')
    {
        return $this->actingAs($this->collaborator)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-15',
            'tiers' => 'Orange CI',
            'label' => 'Piece '.$body,
            'files' => [UploadedFile::fake()->createWithContent('f.pdf', $this->content($body))],
        ], ['Accept' => 'application/json']);
    }

    private function deposit(string $body, string $type = 'FACT-ACH'): Document
    {
        return Document::query()->findOrFail($this->depositResponse($body, $type)->assertCreated()->json('data.0.id'));
    }

    private function addVersion(Document $document, string $body): void
    {
        $this->actingAs($this->collaborator)->post("/api/v1/documents/{$document->id}/versions", [
            'file' => UploadedFile::fake()->createWithContent('f.pdf', $this->content($body)),
            'note' => 'Correction du montant',
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_an_old_version_is_restored_as_a_new_reencrypted_version(): void
    {
        $document = $this->deposit('v1');
        $this->addVersion($document, 'v2');
        $v1 = DocumentVersion::query()->where('document_id', $document->id)->where('version_number', 1)->firstOrFail();

        $this->actingAs($this->collaborator)->postJson("/api/v1/documents/{$document->id}/versions/{$v1->id}/restore", ['comment' => 'Retour au relevé initial'])
            ->assertCreated()
            ->assertJsonPath('message', 'Version 1 restaurée en version 3.')
            ->assertJsonPath('data.versions_count', 3);

        $v3 = DocumentVersion::query()->where('document_id', $document->id)->where('version_number', 3)->firstOrFail();
        $this->assertSame('Restauration de la version 1 : Retour au relevé initial', $v3->note);
        $this->assertNotSame($v1->storage_path, $v3->storage_path);
        $this->assertNotSame($v1->wrapped_key, $v3->wrapped_key);
        $this->assertSame($v1->content_hmac, $v3->content_hmac);
        $this->assertSame($v1->size_bytes, $v3->size_bytes);
        $this->assertSame($v3->id, $document->fresh()->current_version_id);

        $download = $this->actingAs($this->collaborator)->get("/api/v1/documents/{$document->id}/download")->assertOk();
        $this->assertSame($this->content('v1'), $download->streamedContent());
        // L'historique reste intact : la version 2 est toujours téléchargeable.
        $v2 = DocumentVersion::query()->where('document_id', $document->id)->where('version_number', 2)->firstOrFail();
        $this->assertSame($this->content('v2'), $this->actingAs($this->collaborator)->get("/api/v1/documents/{$document->id}/versions/{$v2->id}/download")->streamedContent());

        $log = AuditLog::query()->where('event', AuditEvent::DocumentVersionRestored)->firstOrFail();
        $this->assertSame(1, $log->details['restored_from']);
        $this->assertSame(3, $log->details['version']);
    }

    public function test_restoring_follows_the_rules_of_a_new_version(): void
    {
        $document = $this->deposit('v1');
        $current = DocumentVersion::query()->findOrFail($document->current_version_id);

        $this->actingAs($this->collaborator)->postJson("/api/v1/documents/{$document->id}/versions/{$current->id}/restore")
            ->assertUnprocessable()->assertJsonValidationErrors(['version' => 'déjà la version courante']);

        $this->addVersion($document, 'v2');
        $intern = $this->makeUser(RoleName::Intern, ['department_id' => $this->compta->id]);
        // Stagiaire : pas de documents.edit, donc pas de restauration.
        $this->actingAs($intern)->postJson("/api/v1/documents/{$document->id}/versions/{$current->id}/restore")->assertForbidden();

        // Document validé : la restauration le renvoie En attente (V8), s'il existe un valideur.
        $this->makeUser(RoleName::DepartmentManager, ['department_id' => $this->compta->id]);
        $document->forceFill(['status' => Document::STATUS_APPROVED])->save();
        $type = DocumentType::query()->find($document->document_type_id);
        $type->forceFill(['requires_validation' => true])->save();
        $this->actingAs($this->collaborator)->postJson("/api/v1/documents/{$document->id}/versions/{$current->id}/restore")->assertCreated();
        $this->assertSame(Document::STATUS_PENDING, $document->fresh()->status);
    }

    public function test_an_unreadable_version_cannot_be_restored(): void
    {
        $document = $this->deposit('v1');
        $v1 = DocumentVersion::query()->findOrFail($document->current_version_id);
        $this->addVersion($document, 'v2');
        $raw = Storage::disk('local')->get($v1->storage_path);
        $raw[40] = chr(ord($raw[40]) ^ 0x01);
        Storage::disk('local')->put($v1->storage_path, $raw);
        $files = count(Storage::disk('local')->allFiles('documents'));

        $this->actingAs($this->collaborator)->postJson("/api/v1/documents/{$document->id}/versions/{$v1->id}/restore")
            ->assertStatus(409)->assertJsonPath('code', 'FILE_INTEGRITY');

        $this->assertSame(2, $document->fresh()->versions_count);
        $this->assertCount($files, Storage::disk('local')->allFiles('documents'));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentIntegrityFailed)->count());
    }

    public function test_the_quota_blocks_deposits_versions_and_restorations_beyond_the_limit(): void
    {
        $document = $this->deposit('v1');
        $this->addVersion($document, 'v2');
        $v1 = DocumentVersion::query()->where('document_id', $document->id)->where('version_number', 1)->firstOrFail();

        Company::query()->whereKey($this->defaultCompanyId())->update(['storage_quota_gb' => 1]);
        // Espace presque plein : il reste 100 octets.
        $used = (int) DocumentVersion::query()->sum('size_bytes');
        $v1->forceFill(['size_bytes' => $v1->size_bytes + self::GB - $used - 100])->save();

        $this->depositResponse('nouveau')->assertUnprocessable()->assertJsonValidationErrors(['files' => 'Quota de stockage atteint']);
        $this->actingAs($this->collaborator)->post("/api/v1/documents/{$document->id}/versions", [
            'file' => UploadedFile::fake()->createWithContent('f.pdf', $this->content('v3')),
            'note' => 'Correction du montant',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['file' => 'Quota de stockage atteint']);
        $this->actingAs($this->collaborator)->postJson("/api/v1/documents/{$document->id}/versions/{$v1->id}/restore")
            ->assertUnprocessable()->assertJsonValidationErrors(['version' => 'Quota de stockage atteint']);

        // Quota retiré (illimité) : le dépôt passe.
        Company::query()->whereKey($this->defaultCompanyId())->update(['storage_quota_gb' => null]);
        $this->depositResponse('nouveau')->assertCreated();
    }

    public function test_crossing_eighty_percent_alerts_the_ged_managers_once(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $document = $this->deposit('v1');
        Company::query()->whereKey($this->defaultCompanyId())->update(['storage_quota_gb' => 1]);
        $version = DocumentVersion::query()->findOrFail($document->current_version_id);
        $version->forceFill(['size_bytes' => (int) (self::GB * 0.8) - 50])->save();

        $this->depositResponse('franchit')->assertCreated();
        $this->assertSame(1, UserNotification::query()->where('user_id', $ged->id)->where('kind', 'storage.alert')->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $this->collaborator->id)->where('kind', 'storage.alert')->count());

        $this->depositResponse('apres')->assertCreated();
        $this->assertSame(1, UserNotification::query()->where('user_id', $ged->id)->where('kind', 'storage.alert')->count());

        $this->actingAs($ged)->getJson('/api/v1/settings')->assertOk()
            ->assertJsonPath('storage.quota_bytes', self::GB)
            ->assertJsonPath('storage.percent', 80)
            ->assertJsonPath('storage.alert_percent', 80);
    }

    public function test_only_the_platform_sets_the_quota_and_sees_the_usage(): void
    {
        $this->deposit('v1');
        $platform = $this->makeUser(RoleName::SuperAdmin);
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $company = $this->defaultCompanyId();

        $this->actingAs($admin)->patchJson("/api/v1/companies/{$company}", ['storage_quota_gb' => 500])->assertForbidden();

        $this->actingAs($platform)->patchJson("/api/v1/companies/{$company}", ['storage_quota_gb' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['storage_quota_gb']);
        $this->actingAs($platform)->patchJson("/api/v1/companies/{$company}", ['storage_quota_gb' => 50])
            ->assertOk()
            ->assertJsonPath('data.storage_quota_gb', 50)
            ->assertJsonPath('data.storage_used_bytes', (int) DocumentVersion::query()->sum('size_bytes'));
        $this->actingAs($platform)->patchJson("/api/v1/companies/{$company}", ['storage_quota_gb' => null])
            ->assertOk()->assertJsonPath('data.storage_quota_gb', null);

        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::CompanyUpdated)->count());
    }
}
