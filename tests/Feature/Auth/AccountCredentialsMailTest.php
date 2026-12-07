<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountCredentialsNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Identifiants envoyés par e-mail (08/12/2026) : l'administrateur ne voit jamais le mot de passe
 * généré ; le titulaire reçoit son adresse e-mail et son mot de passe, avec les étapes de connexion.
 */
class AccountCredentialsMailTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_the_new_account_receives_its_email_and_password_and_the_administrator_never_sees_it(): void
    {
        Notification::fake();
        $admin = $this->makeUser(RoleName::CompanyAdmin);

        $response = $this->actingAs($admin)->postJson('/api/v1/admin/users', ['name' => 'Fatou Bamba', 'email' => 'f.bamba@exemple.test', 'role' => 'collaborateur'])
            ->assertCreated()
            ->assertJsonPath('credentials_sent', true)
            ->assertJsonPath('message', 'Compte créé. Les identifiants de connexion ont été envoyés par e-mail à f.bamba@exemple.test.');
        $password = $this->credentialsSentTo('f.bamba@exemple.test');
        $this->assertStringNotContainsString($password, $response->getContent());

        // Le message : identifiant, mot de passe à copier, lien de connexion et étapes.
        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $mail = (new AccountCredentialsNotification($password))->toMail($user);
        $html = (string) $mail->render();
        $this->assertSame('Vos identifiants de connexion à la GED DC-KNOWING', $mail->subject);
        $this->assertStringContainsString('f.bamba@exemple.test', $html);
        $this->assertStringContainsString($password, $html);
        $this->assertStringContainsString(config('app.frontend_url').'/connexion', $html);
        $this->assertStringContainsString('vous devrez choisir votre propre mot de passe', $html);

        // Jamais dans le journal d'activité, jamais en file d'attente (table des tâches).
        $this->assertStringNotContainsString($password, json_encode(AuditLog::query()->pluck('details')));
        $this->assertTrue(AuditLog::query()->where('event', AuditEvent::UserCreated->value)->sole()->details['credentials_sent']);
        $this->assertNotInstanceOf(ShouldQueue::class, new AccountCredentialsNotification($password));
    }

    public function test_a_password_defined_with_special_characters_is_shown_exactly(): void
    {
        $user = $this->makeUser(attributes: ['name' => 'Awa Koné', 'email' => 'a.kone@exemple.test']);
        $html = (string) (new AccountCredentialsNotification("Ab1*_<'&`x", mustChange: false))->toMail($user)->render();

        // Affiché tel quel : aucun signe Markdown interprété, aucune entité HTML visible.
        $this->assertStringContainsString("Ab1*_&lt;'&amp;`x", $html);
        $this->assertStringContainsString('Vous pourrez modifier ce mot de passe', $html);
    }

    public function test_a_mail_failure_keeps_the_account_and_tells_the_administrator_without_logging_the_password(): void
    {
        Mail::extend('panne', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Connexion au serveur SMTP refusée.');
            }

            public function __toString(): string
            {
                return 'panne://';
            }
        });
        config(['mail.mailers.panne' => ['transport' => 'panne'], 'mail.default' => 'panne']);
        Log::spy();
        $admin = $this->makeUser(RoleName::CompanyAdmin);

        $this->actingAs($admin)->postJson('/api/v1/admin/users', ['name' => 'Fatou Bamba', 'email' => 'f.bamba@exemple.test', 'role' => 'collaborateur'])
            ->assertCreated()
            ->assertJsonPath('credentials_sent', false)
            ->assertJsonMissingPath('temporary_password')
            ->assertJsonPath('message', 'Compte créé. L\'e-mail des identifiants n\'a pas pu être envoyé : vérifiez la messagerie du serveur, puis utilisez « Renvoyer les identifiants » sur ce compte.');

        $this->assertDatabaseHas('users', ['email' => 'f.bamba@exemple.test']);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Envoi des identifiants de connexion impossible.'
            && $context['exception'] === TransportException::class
            && ! array_key_exists('password', $context))->once();

        // Messagerie rétablie : « Renvoyer les identifiants » génère et envoie un nouveau mot de passe.
        Notification::fake();
        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$user->id}/reset-password")->assertOk()->assertJsonPath('credentials_sent', true);
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $this->credentialsSentTo('f.bamba@exemple.test'))->assertOk();
    }
}
