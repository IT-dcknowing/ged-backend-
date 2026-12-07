<?php

namespace Tests\Feature\Companies;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Identifiants du premier administrateur d'une organisation (02/12/2026) : mot de passe généré
 * (affiché une seule fois) ou défini par le Super Administrateur ; changement à la première
 * connexion exigé ou non ; jamais de mot de passe dans le journal.
 */
class CompanyAdministratorCredentialsTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Company $acme;

    private User $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();

        $this->platform = $this->makeUser(RoleName::SuperAdmin);
        $id = $this->actingAs($this->platform)->postJson('/api/v1/companies', ['code' => 'ACME', 'name' => 'ACME Industries', 'type' => 'entreprise'])
            ->assertCreated()->json('data.id');
        $this->acme = Company::query()->findOrFail($id);
    }

    private function createAdministrator(array $payload)
    {
        return $this->actingAs($this->platform)->postJson("/api/v1/companies/{$this->acme->id}/administrators", [
            'name' => 'Admin ACME', 'email' => 'admin@acme.test', ...$payload,
        ]);
    }

    public function test_the_super_administrator_defines_the_password_without_forcing_a_change(): void
    {
        Notification::fake();
        $response = $this->createAdministrator([
            'password' => 'AcmeAdmin2026', 'password_confirmation' => 'AcmeAdmin2026', 'must_change_password' => false,
        ])->assertCreated()
            ->assertJsonMissingPath('temporary_password')
            ->assertJsonPath('message', 'Administrateur créé. Les identifiants de connexion ont été envoyés par e-mail à admin@acme.test.');
        $this->assertSame('AcmeAdmin2026', $this->credentialsSentTo('admin@acme.test'));

        $admin = User::where('email', 'admin@acme.test')->sole();
        $this->assertTrue(Hash::check('AcmeAdmin2026', $admin->password));
        $this->assertFalse($admin->must_change_password);
        $this->assertSame('admin_compagnie', $response->json('data.role.key'));

        // Le journal indique l'origine du mot de passe, jamais sa valeur.
        $log = AuditLog::query()->where('event', AuditEvent::UserCreated->value)->latest('id')->first();
        $this->assertSame('defined', $log->details['password']);
        $this->assertFalse($log->details['must_change_password']);
        $this->assertStringNotContainsString('AcmeAdmin2026', json_encode($log->details));

        // Connexion directe, sans passage obligé par le changement de mot de passe.
        $this->newBrowser();
        $this->attemptLogin('admin@acme.test', 'AcmeAdmin2026')->assertOk()->assertJsonPath('data.must_change_password', false);
    }

    public function test_a_generated_password_is_shown_once_and_the_change_can_be_required_or_not(): void
    {
        Notification::fake();
        $this->createAdministrator(['must_change_password' => false])->assertCreated()->assertJsonMissingPath('temporary_password');
        $this->assertSame(14, strlen($this->credentialsSentTo('admin@acme.test')));
        $this->assertFalse(User::where('email', 'admin@acme.test')->sole()->must_change_password);

        // Sans précision, le changement reste exigé (comportement d'origine).
        $this->actingAs($this->platform)->postJson("/api/v1/companies/{$this->acme->id}/administrators", ['name' => 'Second admin', 'email' => 'second@acme.test'])
            ->assertCreated();
        $this->assertTrue(User::where('email', 'second@acme.test')->sole()->must_change_password);
        $this->assertSame('generated', AuditLog::query()->where('event', AuditEvent::UserCreated->value)->latest('id')->first()->details['password']);
    }

    public function test_a_defined_password_follows_the_password_policy(): void
    {
        $this->createAdministrator(['password' => 'court', 'password_confirmation' => 'court'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->createAdministrator(['password' => 'AcmeAdmin2026', 'password_confirmation' => 'Different2026'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'pas identiques']);

        $this->assertDatabaseMissing('users', ['email' => 'admin@acme.test']);
    }
}
