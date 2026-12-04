<?php

namespace Tests\Feature\Settings;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Department;
use App\Models\DocumentCategory;
use App\Models\DocumentType;
use App\Models\Exercise;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Paramètres (maquette : vSettings, décisions S1 à S4) : vue d'ensemble, réglages de dépôt,
 * d'archivage et de notification, types (création, modification, désactivation), catégories.
 */
class CompanySettingsTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        app(FolderService::class)->ensureCabinetTree();
        $this->client = Client::create(['code' => 'CLI-0042', 'name' => 'KANGA DISTRIBUTION', 'is_active' => true]);
        $this->client->departments()->attach($compta->id);
        app(FolderService::class)->createForClient($this->client);
        app(ExerciseService::class)->open($this->client, 2026, null);
    }

    private function deposit($user, array $files, string $type = 'FACT-ACH')
    {
        return $this->actingAs($user)->post('/api/v1/documents', [
            'space' => 'client',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', $type)->value('id'),
            'exercise' => 2026,
            'document_date' => '2026-03-15',
            'files' => $files,
        ], ['Accept' => 'application/json']);
    }

    private function pdf(string $body, int $padKb = 0): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($body.'.pdf', "%PDF-1.4\n% {$body}\n".str_repeat('a', $padKb * 1024)."\n%%EOF\n");
    }

    public function test_the_overview_follows_the_profile(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $data = $this->actingAs($ged)->getJson('/api/v1/settings')->assertOk()->json();

        $this->assertSame(['manage' => false, 'documentary' => true], $data['can']);
        $this->assertSame(500, $data['settings']['deposit.max_mb']);
        $this->assertSame(0, $data['settings']['archive.delay_years']);
        $formats = collect($data['deposit']['formats'])->keyBy('ext');
        $this->assertTrue($formats['pdf']['allowed']);
        $this->assertTrue($formats['zip']['allowed']);
        $this->assertFalse($formats['rar']['allowed']);
        $this->assertTrue($formats['html']['active']);
        $this->assertContains('EXE', $data['deposit']['forbidden']);
        $this->assertCount(54, $data['types']);
        $this->assertNotEmpty($data['types'][0]['category']['name']);
        $this->assertNotEmpty($data['categories']);
        $this->assertContains('perm/jur', array_column($data['targets'], 'key'));

        $this->actingAs($this->makeUser(RoleName::Collaborator))->getJson('/api/v1/settings')->assertForbidden();
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/settings')->assertForbidden();
    }

    public function test_deposit_settings_are_validated_journaled_and_applied(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);

        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['deposit.max_mb' => 300]])
            ->assertUnprocessable()->assertJsonValidationErrors(['deposit.max_mb']);
        // Notifications : réservées à settings.manage (maquette).
        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['notify.digest' => true]])->assertForbidden();

        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['deposit.max_mb' => 25, 'deposit.multiple' => false]])
            ->assertOk()->assertJson(['settings' => ['deposit.max_mb' => 25, 'deposit.multiple' => false]]);

        $log = AuditLog::query()->where('event', AuditEvent::SettingsUpdated->value)->sole();
        $this->assertSame(['deposit.max_mb' => 500, 'deposit.multiple' => true], $log->details['before']);

        $this->deposit($ged, [$this->pdf('a'), $this->pdf('b')])->assertUnprocessable()->assertJsonValidationErrors(['files' => 'dépôt multiple']);
        $this->deposit($ged, [$this->pdf('c')])->assertCreated();
    }

    public function test_notifications_are_set_by_the_company_administrator(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);

        $this->actingAs($admin)->patchJson('/api/v1/settings', ['settings' => ['notify.digest' => true, 'notify.rejection' => false]])
            ->assertOk()->assertJson(['settings' => ['notify.digest' => true, 'notify.rejection' => false]]);
        $this->actingAs($admin)->patchJson('/api/v1/settings', ['settings' => ['notify.digest' => 'oui']])
            ->assertUnprocessable()->assertJsonValidationErrors(['notify.digest']);
        $this->actingAs($admin)->patchJson('/api/v1/settings', ['settings' => ['inconnu' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['inconnu']);
    }

    public function test_the_archive_delay_postpones_the_proposal(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $director = $this->makeUser(RoleName::Director);
        $exercise = app(ExerciseService::class)->open($this->client, 2025, null);
        app(ExerciseService::class)->close($exercise, $director);

        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['archive.delay_years' => 5]])->assertOk();

        $this->actingAs($ged)->postJson("/api/v1/exercises/{$exercise->id}/archive/propose")
            ->assertUnprocessable()->assertJsonValidationErrors(['exercise' => '01/01/2031']);
        $row = collect($this->actingAs($ged)->getJson('/api/v1/archives')->json('candidates'))->firstWhere('id', $exercise->id);
        $this->assertSame('2031-01-01', $row['proposable_from']);
        $this->assertFalse($row['can']['propose']);

        $this->actingAs($ged)->patchJson('/api/v1/settings', ['settings' => ['archive.delay_years' => 0]])->assertOk();
        $this->actingAs($ged)->postJson("/api/v1/exercises/{$exercise->id}/archive/propose")->assertOk();
        $this->assertSame(Exercise::STATUT_CLOTURE, $exercise->fresh()->statut);
    }

    public function test_types_are_created_updated_and_deactivated_never_recoded(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $category = DocumentCategory::query()->where('code', 'PERMANENT')->firstOrFail();

        $this->actingAs($ged)->postJson('/api/v1/document-types', ['document_category_id' => $category->id, 'code' => 'BAD_CODE', 'name' => 'Attestation', 'target' => 'perm/jur'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $id = $this->actingAs($ged)->postJson('/api/v1/document-types', [
            'document_category_id' => $category->id, 'code' => 'ATT-REG', 'name' => 'Attestation de régularité', 'target' => 'perm/fis', 'requires_validation' => true,
        ])->assertCreated()->assertJsonPath('data.space', 'client')->assertJsonPath('data.requires_validation', true)->json('data.id');

        $this->actingAs($ged)->patchJson("/api/v1/document-types/{$id}", ['name' => 'Attestation de régularité fiscale', 'code' => 'AUTRE'])
            ->assertOk()->assertJsonPath('data.code', 'ATT-REG')->assertJsonPath('data.name', 'Attestation de régularité fiscale');

        // Désactivation : le type disparaît du dépôt guidé et le dépôt est refusé.
        $this->actingAs($ged)->patchJson("/api/v1/document-types/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertNotContains('ATT-REG', array_column($this->actingAs($ged)->getJson('/api/v1/explorer/types')->json('data'), 'code'));
        $this->deposit($ged, [$this->pdf('att')], 'ATT-REG')->assertUnprocessable()->assertJsonValidationErrors(['document_type_id' => 'désactivé']);

        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::DocumentTypeCreated->value)->count());
        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::DocumentTypeUpdated->value)->count());
        $this->actingAs($this->makeUser(RoleName::Collaborator))->patchJson("/api/v1/document-types/{$id}", ['is_active' => true])->assertForbidden();
    }

    public function test_categories_are_renamed_only(): void
    {
        $ged = $this->makeUser(RoleName::GedManager);
        $category = DocumentCategory::query()->firstOrFail();

        $this->actingAs($ged)->patchJson("/api/v1/document-categories/{$category->id}", ['name' => 'X'])->assertUnprocessable();
        $this->actingAs($ged)->patchJson("/api/v1/document-categories/{$category->id}", ['name' => 'Pièces justificatives'])
            ->assertOk()->assertJsonPath('data.name', 'Pièces justificatives');
        $this->assertSame('Pièces justificatives', AuditLog::query()->where('event', AuditEvent::DocumentCategoryRenamed->value)->sole()->details['after']);
        $this->actingAs($this->makeUser(RoleName::Collaborator))->patchJson("/api/v1/document-categories/{$category->id}", ['name' => 'Essai'])->assertForbidden();
    }
}
