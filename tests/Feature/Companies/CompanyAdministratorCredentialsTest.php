<?php

namespace Tests\Feature\Companies;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Identifiants du premier administrateur d'une organisation. Invitations (08/12/2026) : comme pour
 * tout compte, le mot de passe est généré et envoyé par e-mail au titulaire, à changer à la première
 * connexion ; le Super Administrateur ne le choisit plus et ne peut pas dispenser de le changer.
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

    private function createAdministrator(array $payload = [])
    {
        return $this->actingAs($this->platform)->postJson("/api/v1/companies/{$this->acme->id}/administrators", [
            'name' => 'Admin ACME', 'email' => 'admin@acme.test', ...$payload,
        ]);
    }

    public function test_the_first_administrator_receives_a_generated_password_to_change(): void
    {
        Notification::fake();
        $response = $this->createAdministrator()->assertCreated()
            ->assertJsonMissingPath('temporary_password')
            ->assertJsonPath('credentials_sent', null)
            ->assertJsonPath('invitation.status', 'en_attente')
            ->assertJsonPath('message', 'Administrateur créé. L\'invitation est en cours d\'envoi à admin@acme.test : son état s\'affiche sur le compte.');
        $password = $this->credentialsSentTo('admin@acme.test');
        $this->assertSame(14, strlen($password));
        $this->assertStringNotContainsString($password, $response->getContent());

        $admin = User::where('email', 'admin@acme.test')->sole();
        $this->assertTrue($admin->must_change_password);
        $this->assertSame('admin_compagnie', $response->json('data.role.key'));

        $log = AuditLog::query()->where('event', AuditEvent::UserCreated->value)->latest('id')->first();
        $this->assertSame('generated', $log->details['password']);
        $this->assertStringNotContainsString($password, json_encode($log->details));

        // Première connexion : changement obligatoire.
        $this->newBrowser();
        $this->attemptLogin('admin@acme.test', $password)->assertOk()->assertJsonPath('data.must_change_password', true);
    }

    public function test_the_super_administrator_can_no_longer_choose_the_password_nor_waive_its_change(): void
    {
        $this->createAdministrator(['password' => 'AcmeAdmin2026', 'password_confirmation' => 'AcmeAdmin2026'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'généré automatiquement']);
        $this->createAdministrator(['must_change_password' => false])
            ->assertUnprocessable()->assertJsonValidationErrors(['must_change_password']);

        $this->assertDatabaseMissing('users', ['email' => 'admin@acme.test']);
    }
}
