<?php

namespace App\Services\Security;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Notifications\AccountCredentialsNotification;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * Invitations (08/12/2026) : envoi par e-mail du mot de passe temporaire au titulaire du compte, et
 * suivi de l'envoi (en attente, envoyée, échec ; expirée et acceptée sont calculées sur le compte).
 *
 * - Le mot de passe n'est jamais enregistré en clair : ni en base, ni dans la file d'attente, ni
 *   dans les journaux, ni dans une réponse de l'API.
 * - Envoi juste après la réponse (08/12/2026) : l'administrateur n'attend plus le serveur de
 *   messagerie (plusieurs secondes) ; le mot de passe ne reste qu'en mémoire jusqu'à l'envoi, et
 *   l'état de l'invitation (en attente, puis envoyée ou non envoyée) s'affiche dans la liste.
 * - Messagerie « log » (développement) : le message serait écrit en clair dans le journal technique ;
 *   l'invitation n'est donc pas envoyée et passe en échec « messagerie non configurée ».
 * - Un échec ne supprime pas le compte : son état reste visible et l'invitation peut être renvoyée.
 * - Pas d'envois en rafale : un envoi à la fois par compte (verrou), et un délai minimal entre deux.
 */
class AccountInvitationService
{
    /** Libellés des causes d'échec, montrés à l'administrateur (jamais le message technique). */
    public const ERRORS = [
        'mailer_not_configured' => 'La messagerie du serveur n\'est pas configurée : renseignez les paramètres SMTP.',
        'smtp_unreachable' => 'Le serveur de messagerie est injoignable.',
        'smtp_auth' => 'Le serveur de messagerie a refusé l\'identification de la GED : vérifiez les identifiants SMTP.',
        'address_rejected' => 'L\'adresse e-mail a été refusée par le serveur de messagerie.',
        'address_invalid' => 'L\'adresse e-mail n\'est pas valide.',
        'temporary' => 'Erreur temporaire du serveur de messagerie : réessayez dans quelques minutes.',
        'unknown' => 'L\'envoi a échoué (détail dans le journal technique du serveur).',
    ];

    /** Messageries qui écriraient le mot de passe en clair dans un journal. */
    private const UNSAFE_MAILERS = ['log'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Envoie l'invitation juste après la réponse HTTP, puis libère le verrou et journalise le résultat
     * (« Invitation envoyée » ou « Invitation non envoyée »). Hors requête HTTP (commande artisan),
     * l'envoi est immédiat.
     *
     * @return bool|null résultat de l'envoi s'il est immédiat, null s'il part après la réponse
     */
    public function dispatch(User $user, #[\SensitiveParameter] string $password, string $reason, Lock $lock, User $actor): ?bool
    {
        $user->forceFill(['invitation_status' => User::INVITATION_PENDING, 'invitation_error' => null])->saveQuietly();

        $run = function () use ($user, $password, $reason, $lock, $actor): bool {
            try {
                $sent = $this->send($user, $password, $reason);
            } finally {
                $lock->release();
            }

            $this->audit->log($sent ? AuditEvent::UserInvitationSent : AuditEvent::UserInvitationFailed, $sent, $user, details: array_filter([
                'reason' => $reason,
                'error' => $user->invitation_error,
            ], fn ($value) => $value !== null), actor: $actor);

            return $sent;
        };

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return $run();
        }

        $done = false;

        app()->terminating(function () use ($run, &$done) {
            // Une seule fois, même si l'application termine plusieurs requêtes (tests, serveurs persistants).
            if ($done) {
                return;
            }
            $done = true;

            try {
                $run();
            } catch (Throwable $e) {
                // Réponse déjà partie : l'incident est journalisé, l'invitation reste « en attente ».
                report($e);
            }
        });

        return null;
    }

    /**
     * Réserve l'envoi d'une invitation au compte : refus si un envoi est en cours ou vient d'avoir
     * lieu. À libérer avec release() une fois l'envoi terminé.
     */
    public function reserve(User $user): Lock
    {
        $lock = Cache::lock('invitation:'.$user->id, 60);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['invitation' => 'Une invitation est déjà en cours d\'envoi pour ce compte.']);
        }

        $cooldown = (int) config('auth.invitations.resend_cooldown_seconds', 60);

        if ($cooldown > 0 && $user->invitation_status === User::INVITATION_SENT
            && $user->invitation_sent_at !== null && $user->invitation_sent_at->gt(now()->subSeconds($cooldown))) {
            $lock->release();

            throw ValidationException::withMessages([
                'invitation' => 'Une invitation vient d\'être envoyée à '.$user->email.' : patientez une minute avant de la renvoyer.',
            ]);
        }

        return $lock;
    }

    /**
     * Envoie le mot de passe temporaire au titulaire et enregistre le résultat.
     *
     * @return bool vrai si l'e-mail est parti
     */
    public function send(User $user, #[\SensitiveParameter] string $password, string $reason): bool
    {
        $user->forceFill(['invitation_status' => User::INVITATION_PENDING, 'invitation_error' => null])->saveQuietly();

        $error = in_array(config('mail.default'), self::UNSAFE_MAILERS, true) ? 'mailer_not_configured' : null;

        if ($error === null) {
            try {
                $user->notify(new AccountCredentialsNotification($password, $reason, true, $user->temporary_password_expires_at));
            } catch (Throwable $e) {
                $error = self::classify($e);
                // Jamais le mot de passe : le compte, la cause et le message du serveur de messagerie.
                Log::error('Envoi des identifiants de connexion impossible.', [
                    'user_id' => $user->id,
                    'reason' => $reason,
                    'cause' => $error,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        } else {
            Log::warning('Invitation non envoyée : messagerie « log », le mot de passe serait écrit dans le journal.', ['user_id' => $user->id]);
        }

        $user->forceFill($error === null
            ? ['invitation_status' => User::INVITATION_SENT, 'invitation_sent_at' => now(), 'invitation_error' => null]
            : ['invitation_status' => User::INVITATION_FAILED, 'invitation_error' => $error])->saveQuietly();

        return $error === null;
    }

    /**
     * Cause d'un échec d'envoi, d'après l'exception de la messagerie.
     */
    public static function classify(Throwable $e): string
    {
        if ($e instanceof RfcComplianceException) {
            return 'address_invalid';
        }

        if (! $e instanceof TransportExceptionInterface) {
            return 'unknown';
        }

        $message = mb_strtolower($e->getMessage());

        return match (true) {
            str_contains($message, 'authenticat') || str_contains($message, 'code "535"') || str_contains($message, 'code "534"') => 'smtp_auth',
            str_contains($message, 'could not be established') || str_contains($message, 'unable to connect')
                || str_contains($message, 'connection refused') || str_contains($message, 'timed out') => 'smtp_unreachable',
            (bool) preg_match('/code "55[0-4]"/', $message) => 'address_rejected',
            (bool) preg_match('/code "4\d\d"/', $message) => 'temporary',
            default => 'unknown',
        };
    }
}
