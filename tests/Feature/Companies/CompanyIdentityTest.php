<?php

namespace Tests\Feature\Companies;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Company;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Fiche d'identité de l'organisation (02/12/2026) : renseignée par le Super Administrateur, tenue à
 * jour par l'Administrateur de l'organisation, reprise dans l'en-tête, les e-mails et l'export du journal.
 */
class CompanyIdentityTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Company $dck;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');

        $this->dck = Company::query()->where('code', 'DCK')->sole();
    }

    public function test_the_super_administrator_fills_the_identity_at_creation(): void
    {
        $platform = $this->makeUser(RoleName::SuperAdmin);

        $this->actingAs($platform)->postJson('/api/v1/companies', [
            'code' => 'ACME', 'name' => 'ACME Industries', 'type' => 'entreprise',
            'short_name' => ' ACME ', 'legal_form' => 'SARL', 'rccm' => 'CI-ABJ-2026-B-1',
            'signatory_name' => 'Awa Koné', 'signatory_title' => 'Directrice générale',
        ])->assertCreated()
            ->assertJsonPath('data.short_name', 'ACME')
            ->assertJsonPath('data.legal_form', 'SARL')
            ->assertJsonPath('data.signatory_name', 'Awa Koné')
            ->assertJsonPath('data.signatory_title', 'Directrice générale')
            ->assertJsonPath('data.stamp_url', null);

        $this->actingAs($platform)->postJson('/api/v1/companies', [
            'code' => 'LONG', 'name' => 'Sigle trop long', 'type' => 'cabinet', 'short_name' => str_repeat('A', 31),
        ])->assertUnprocessable()->assertJsonValidationErrors(['short_name' => '30 caractères']);
    }

    public function test_the_company_administrator_keeps_the_identity_up_to_date(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);

        $this->actingAs($admin)->getJson('/api/v1/company/identity')->assertOk()
            ->assertJsonPath('data.code', 'DCK')
            ->assertJsonPath('data.type', 'cabinet');

        $this->actingAs($admin)->patchJson('/api/v1/company/identity', [
            'short_name' => 'DCK', 'legal_form' => 'SARL', 'address' => 'Abidjan, Cocody',
            'signatory_name' => 'Yao Kouassi', 'signatory_title' => 'Associé gérant', 'phone' => '',
        ])->assertOk()
            ->assertJsonPath('message', 'Fiche d\'identité enregistrée.')
            ->assertJsonPath('data.legal_form', 'SARL')
            ->assertJsonPath('data.phone', null);

        $this->assertSame('Yao Kouassi, Associé gérant', $this->dck->fresh()->signatory());
        $log = AuditLog::query()->where('event', AuditEvent::CompanyUpdated->value)->sole();
        $this->assertEqualsCanonicalizing(['short_name', 'legal_form', 'address', 'signatory_name', 'signatory_title'], $log->details['fields']);

        // L'en-tête de l'application reprend le sigle.
        $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.company.short_name', 'DCK');

        // Code, type et quota restent réservés au Super Administrateur.
        $this->actingAs($admin)->patchJson('/api/v1/company/identity', ['code' => 'AUTRE', 'type' => 'entreprise', 'storage_quota_gb' => 999])
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'type', 'storage_quota_gb']);
        $this->assertSame('DCK', $this->dck->fresh()->code);
    }

    public function test_the_identity_sheet_is_reserved_to_the_company_administrator(): void
    {
        foreach ([RoleName::Collaborator, RoleName::Director, RoleName::GedManager] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user)->getJson('/api/v1/company/identity')->assertForbidden();
            $this->actingAs($user)->patchJson('/api/v1/company/identity', ['short_name' => 'X'])->assertForbidden();
            $this->newBrowser();
        }

        // Le Super Administrateur n'a pas d'organisation propre : il passe par le module Compagnies.
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/company/identity')->assertForbidden();
    }

    public function test_the_stamp_is_uploaded_and_only_served_to_administrators(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);

        $url = $this->actingAs($admin)->post('/api/v1/company/stamp', ['stamp' => UploadedFile::fake()->image('cachet.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('message', 'Cachet enregistré.')->json('data.stamp_url');
        $this->assertStringStartsWith('/api/v1/company/stamp?v=', $url);
        $path = $this->dck->fresh()->stamp_path;
        Storage::disk('local')->assertExists($path);
        $this->assertStringStartsWith("stamps/{$this->dck->id}/", $path);
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::CompanyStampUpdated->value)->count());

        $this->actingAs($admin)->get('/api/v1/company/stamp')->assertOk();
        $this->actingAs($this->makeUser(RoleName::Collaborator))->get('/api/v1/company/stamp')->assertForbidden();
        $this->newBrowser();
        $this->actingAs($this->makeUser(RoleName::SuperAdmin))->get("/api/v1/companies/{$this->dck->id}/stamp")->assertOk();

        $this->newBrowser();
        $this->actingAs($admin)->post('/api/v1/company/stamp', ['stamp' => UploadedFile::fake()->create('cachet.svg', 5, 'image/svg+xml')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['stamp' => 'PNG, JPG ou WebP']);

        $this->actingAs($admin)->deleteJson('/api/v1/company/stamp')->assertOk()->assertJsonPath('data.stamp_url', null);
        Storage::disk('local')->assertMissing($path);
        $this->assertNull($this->dck->fresh()->stamp_path);
    }

    public function test_emails_carry_the_identity_of_the_organisation(): void
    {
        $this->dck->forceFill(['short_name' => 'DCK', 'legal_form' => 'SARL', 'rccm' => 'CI-ABJ-01', 'address' => 'Abidjan, Plateau', 'phone' => '+225 01 02 03 04'])->save();
        $user = $this->makeUser(RoleName::Collaborator);

        $mail = (new ResetPasswordNotification('jeton'))->toMail($user->fresh());
        $lines = implode("\n", array_merge($mail->introLines, $mail->outroLines));

        $this->assertStringContainsString('GED DCK', $mail->subject);
        $this->assertStringContainsString('DC-KNOWING (DCK), SARL', $lines);
        $this->assertStringContainsString('RCCM CI-ABJ-01', $lines);
        $this->assertStringContainsString('Abidjan, Plateau', $lines);
    }
}
