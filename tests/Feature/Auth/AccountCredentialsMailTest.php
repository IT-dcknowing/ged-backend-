<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountCredentialsNotification;
use App\Services\Security\AccountInvitationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Invitations (08/12/2026) : le mot de passe temporaire est généré, haché, valable 10 minutes et
 * envoyé par e-mail au titulaire ; l'administrateur ne le voit jamais. Suivi de l'invitation
 * (en attente, envoyée, échec, expirée, acceptée), renvoi maîtrisé, aucune fuite du mot de passe.
 */
class AccountCredentialsMailTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->admin = $this->makeUser(RoleName::CompanyAdmin);
    }

    private function create(string $email = 'f.bamba@exemple.test')
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/admin/users', ['name' => 'Fatou Bamba', 'email' => $email, 'role' => 'collaborateur']);
    }

    private function resend(User $user)
    {
        return $this->actingAs($this->admin)->postJson("/api/v1/admin/users/{$user->id}/reset-password");
    }

    /** Messagerie en panne : chaque envoi lève l'exception du serveur SMTP donnée. */
    private function failingMailer(string $error): void
    {
        Mail::extend('panne', fn () => new class($error) extends AbstractTransport
        {
            public function __construct(private readonly string $error)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                throw new TransportException($this->error);
            }

            public function __toString(): string
            {
                return 'panne://';
            }
        });
        config(['mail.mailers.panne' => ['transport' => 'panne'], 'mail.default' => 'panne']);
    }

    public function test_the_new_account_receives_a_professional_invitation_and_the_administrator_never_sees_the_password(): void
    {
        Notification::fake();
        $response = $this->create()
            ->assertCreated()
            // Envoi juste après la réponse (08/12/2026) : l'administrateur n'attend pas la messagerie.
            ->assertJsonPath('credentials_sent', null)
            ->assertJsonPath('invitation.status', 'en_attente')
            ->assertJsonPath('invitation.label', 'Invitation en attente')
            ->assertJsonPath('message', 'Compte créé. L\'invitation est en cours d\'envoi à f.bamba@exemple.test : son état s\'affiche sur le compte.');
        $password = $this->credentialsSentTo('f.bamba@exemple.test');
        $this->assertStringNotContainsString($password, $response->getContent());

        // Mot de passe aléatoire, haché, à changer, valable 10 minutes.
        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $this->assertMatchesRegularExpression('/^(?=.*[A-Z])(?=.*[a-z])(?=.*\d)[A-Za-z\d]{14}$/', $password);
        $this->assertNotSame($password, $user->getRawOriginal('password'));
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertEqualsWithDelta(now()->addMinutes(10)->timestamp, $user->temporary_password_expires_at->timestamp, 5);
        $this->assertNotNull($user->invitation_sent_at);

        // Le message : bienvenue, identifiant, mot de passe, validité, lien et étapes de connexion.
        $mail = (new AccountCredentialsNotification($password, expiresAt: $user->temporary_password_expires_at))->toMail($user);
        $html = (string) $mail->render();
        $this->assertSame('Bienvenue sur la GED DC-KNOWING : vos identifiants de connexion', $mail->subject);
        foreach (['Bienvenue sur la GED DC-KNOWING', 'f.bamba@exemple.test', $password, 'Valable jusqu', config('app.frontend_url').'/connexion', 'Première connexion', 'Choisissez votre propre mot de passe, puis confirmez-le'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('max-width:600px', $html);
        $this->assertStringContainsString('name="viewport"', $html);

        // Jamais dans le journal d'activité, jamais en file d'attente, jamais dans la fiche du compte.
        $this->assertStringNotContainsString($password, json_encode(AuditLog::query()->pluck('details')));
        $this->assertSame(User::INVITATION_SENT, $user->invitation_status);
        $this->assertSame(AccountCredentialsNotification::CREATED, AuditLog::query()->where('event', AuditEvent::UserInvitationSent->value)->sole()->details['reason']);
        $this->assertNotInstanceOf(ShouldQueue::class, new AccountCredentialsNotification($password));
        $show = $this->actingAs($this->admin)->getJson("/api/v1/admin/users/{$user->id}")->assertOk()->assertJsonPath('data.invitation.status', 'envoyee');
        $this->assertStringNotContainsString($password, $show->getContent());
    }

    public function test_no_password_can_be_chosen_by_the_administrator(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/users', [
            'name' => 'Fatou Bamba', 'email' => 'f.bamba@exemple.test', 'role' => 'collaborateur', 'password' => 'Choisi2026Abc',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password' => 'généré automatiquement']);
        $this->assertDatabaseMissing('users', ['email' => 'f.bamba@exemple.test']);
    }

    public function test_the_first_login_forces_a_confirmed_new_password_and_the_temporary_one_stops_working(): void
    {
        Notification::fake();
        $this->create()->assertCreated();
        $temporary = $this->credentialsSentTo('f.bamba@exemple.test');

        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $temporary)->assertOk()->assertJsonPath('data.must_change_password', true);
        $this->assertNotNull(User::query()->where('email', 'f.bamba@exemple.test')->sole()->email_verified_at);
        // Aucun contournement : le reste de l'API est fermé tant que le mot de passe n'est pas changé.
        $this->getJson('/api/v1/dashboard')->assertForbidden()->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        // Confirmation obligatoire, et le mot de passe temporaire ne peut pas être repris.
        $this->putJson('/api/v1/auth/password', ['current_password' => $temporary, 'password' => 'Nouveau2026Abc', 'password_confirmation' => 'Autre2026Abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->putJson('/api/v1/auth/password', ['current_password' => $temporary, 'password' => $temporary, 'password_confirmation' => $temporary])
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->putJson('/api/v1/auth/password', ['current_password' => $temporary, 'password' => 'Nouveau2026Abc', 'password_confirmation' => 'Nouveau2026Abc'])
            ->assertOk()->assertJsonPath('data.must_change_password', false);
        $this->getJson('/api/v1/dashboard')->assertOk();

        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $this->assertNull($user->temporary_password_expires_at);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/users/{$user->id}")->assertJsonPath('data.invitation.status', 'acceptee');

        // Connexion normale avec le nouveau mot de passe ; l'ancien temporaire est refusé.
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $temporary)->assertUnprocessable();
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', 'Nouveau2026Abc')->assertOk()->assertJsonPath('data.must_change_password', false);
    }

    public function test_an_expired_temporary_password_no_longer_opens_a_session_until_a_new_invitation(): void
    {
        config(['auth.invitations.temporary_password_ttl_minutes' => 30]);
        Notification::fake();
        $this->create()->assertCreated();
        $expired = $this->credentialsSentTo('f.bamba@exemple.test');
        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $this->assertEqualsWithDelta(now()->addMinutes(30)->timestamp, $user->temporary_password_expires_at->timestamp, 5);

        $this->travel(31)->minutes();
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $expired)->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'Votre mot de passe temporaire a expiré']);
        $this->assertSame('temporary_password_expired', AuditLog::query()->where('event', AuditEvent::LoginFailed->value)->latest('id')->first()->details['reason']);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/users/{$user->id}")
            ->assertJsonPath('data.invitation.status', 'expiree')->assertJsonPath('data.invitation.label', 'Invitation expirée');

        // Renvoyer l'invitation : nouveau mot de passe valable, l'ancien ne sert plus.
        Notification::fake();
        $this->resend($user)->assertOk()->assertJsonPath('credentials_sent', null)->assertJsonPath('invitation.status', 'en_attente');
        $this->assertSame(User::INVITATION_SENT, $user->fresh()->invitation_status);
        $fresh = $this->credentialsSentTo('f.bamba@exemple.test');
        $this->assertNotSame($expired, $fresh);
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $expired)->assertUnprocessable();
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $fresh)->assertOk()->assertJsonPath('data.must_change_password', true);
    }

    public function test_a_mail_failure_keeps_the_account_records_the_cause_and_never_logs_the_password(): void
    {
        $this->failingMailer('Connection could not be established with host "mail.exemple.test:465": stream_socket_client(): Unable to connect');
        Log::spy();

        $this->create()
            ->assertCreated()
            ->assertJsonPath('credentials_sent', null)
            ->assertJsonMissingPath('temporary_password')
            ->assertJsonPath('invitation.status', 'en_attente');

        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $this->assertSame([User::INVITATION_FAILED, 'smtp_unreachable', null], [$user->invitation_status, $user->invitation_error, $user->invitation_sent_at]);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Envoi des identifiants de connexion impossible.'
            && $context['exception'] === TransportException::class && $context['cause'] === 'smtp_unreachable'
            && ! array_key_exists('password', $context))->once();
        $this->assertSame('smtp_unreachable', AuditLog::query()->where('event', AuditEvent::UserInvitationFailed->value)->sole()->details['error']);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/users/{$user->id}")
            ->assertJsonPath('data.invitation.status', 'echec')
            ->assertJsonPath('data.invitation.error', 'Le serveur de messagerie est injoignable.');

        // Messagerie rétablie : « Renvoyer l'invitation » génère et envoie un nouveau mot de passe.
        config(['mail.default' => 'array']);
        Notification::fake();
        $this->resend($user)->assertOk()->assertJsonPath('credentials_sent', null);
        $this->assertSame(User::INVITATION_SENT, $user->fresh()->invitation_status);
        $this->newBrowser();
        $this->attemptLogin('f.bamba@exemple.test', $this->credentialsSentTo('f.bamba@exemple.test'))->assertOk();
    }

    public function test_the_cause_of_a_failure_is_recognised(): void
    {
        $this->assertSame('smtp_auth', AccountInvitationService::classify(new TransportException('Failed to authenticate on SMTP server with username "ged@exemple.test" using the following authenticators: "LOGIN". Expected response code "235" but got code "535".')));
        $this->assertSame('address_rejected', AccountInvitationService::classify(new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 Mailbox unavailable".')));
        $this->assertSame('temporary', AccountInvitationService::classify(new TransportException('Expected response code "250" but got code "451", with message "451 Try again later".')));
        $this->assertSame('smtp_unreachable', AccountInvitationService::classify(new TransportException('Connection to "mail.exemple.test:465" timed out.')));
        $this->assertSame('unknown', AccountInvitationService::classify(new \RuntimeException('Autre')));
    }

    public function test_the_log_mailer_never_writes_the_password_in_the_logs(): void
    {
        config(['mail.default' => 'log']);
        Notification::fake();
        Log::spy();

        $this->create()->assertCreated()
            ->assertJsonPath('credentials_sent', null);
        $this->assertSame('mailer_not_configured', User::query()->where('email', 'f.bamba@exemple.test')->sole()->invitation_error);
        Notification::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'messagerie « log »'))->once();
    }

    public function test_invitations_cannot_be_sent_in_bursts(): void
    {
        Notification::fake();
        $this->create()->assertCreated();
        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $password = $user->password;

        // Juste après un envoi : refusé, et le mot de passe envoyé reste valable.
        $this->resend($user)->assertUnprocessable()->assertJsonValidationErrors(['invitation' => 'patientez une minute']);
        $this->assertSame($password, $user->fresh()->password);

        // Un envoi déjà en cours pour ce compte : refusé.
        $this->travel(2)->minutes();
        $lock = Cache::lock('invitation:'.$user->id, 60);
        $lock->get();
        $this->resend($user)->assertUnprocessable()->assertJsonValidationErrors(['invitation' => 'déjà en cours']);
        $lock->release();

        $this->resend($user)->assertOk()->assertJsonPath('credentials_sent', null);
        Notification::assertSentToTimes($user, AccountCredentialsNotification::class, 2);
    }

    public function test_only_account_administrators_send_invitations(): void
    {
        Notification::fake();
        $this->create()->assertCreated();
        $user = User::query()->where('email', 'f.bamba@exemple.test')->sole();
        $manager = $this->makeUser(RoleName::DepartmentManager);

        $this->actingAs($manager)->postJson('/api/v1/admin/users', ['name' => 'X', 'email' => 'x@exemple.test', 'role' => 'collaborateur'])->assertForbidden();
        $this->actingAs($manager)->postJson("/api/v1/admin/users/{$user->id}/reset-password")->assertForbidden();
        $this->actingAs($manager)->getJson("/api/v1/admin/users/{$user->id}")->assertForbidden();
        Notification::assertSentToTimes($user, AccountCredentialsNotification::class, 1);
    }
}
