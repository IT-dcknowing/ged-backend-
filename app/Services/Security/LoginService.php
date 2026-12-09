<?php

namespace App\Services\Security;

use App\Enums\AuditEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Vérification des identifiants avec verrouillage et journal (règles A1 à A6, F1, F2).
 */
class LoginService
{
    public const INVALID_CREDENTIALS = 'Adresse e-mail ou mot de passe incorrect.';

    /** Empreinte factice : le temps de réponse reste le même que l'adresse existe ou non. */
    private ?string $dummyHash = null;

    public function __construct(
        private readonly LoginLockoutService $lockouts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Ouvre la session si les identifiants sont valides, sinon lève une erreur de validation.
     *
     * @throws ValidationException
     */
    public function attempt(string $email, #[\SensitiveParameter] string $password): User
    {
        $email = mb_strtolower(trim($email));

        if ($lockedUntil = $this->lockouts->lockedUntil($email)) {
            $this->audit->log(AuditEvent::LoginFailed, false, email: $email, details: ['reason' => 'account_locked']);

            throw ValidationException::withMessages(['email' => $this->lockedMessage($lockedUntil)]);
        }

        $user = User::query()->where('email', $email)->first();
        $valid = Hash::check($password, $user?->password ?? $this->dummyHash()) && $user !== null;

        if (! $valid) {
            $lockedUntil = $this->lockouts->recordFailure($email);
            $this->audit->log(AuditEvent::LoginFailed, false, $user, $email, ['reason' => 'invalid_credentials']);

            if ($lockedUntil) {
                $this->audit->log(AuditEvent::AccountLocked, false, $user, $email, [
                    'locked_until' => $lockedUntil->toIso8601String(),
                    'attempts' => LoginLockoutService::MAX_ATTEMPTS,
                ]);

                throw ValidationException::withMessages(['email' => $this->lockedMessage($lockedUntil)]);
            }

            throw ValidationException::withMessages(['email' => self::INVALID_CREDENTIALS]);
        }

        // Mot de passe correct mais compte désactivé : ce message ne permet pas de deviner une adresse.
        if (! $user->is_active) {
            $this->audit->log(AuditEvent::LoginFailed, false, $user, $email, ['reason' => 'account_inactive']);

            throw ValidationException::withMessages([
                'email' => 'Ce compte est désactivé. Contactez l\'administrateur de la GED.',
            ]);
        }

        // Étape A : les comptes d'une compagnie désactivée ne se connectent plus.
        if ($user->belongsToInactiveCompany()) {
            $this->audit->log(AuditEvent::LoginFailed, false, $user, $email, ['reason' => 'company_inactive']);

            throw ValidationException::withMessages([
                'email' => 'La compagnie de ce compte est désactivée. Contactez l\'administrateur de la plateforme.',
            ]);
        }

        // Invitations (08/12/2026) : un mot de passe temporaire expiré ne permet plus de se connecter.
        if ($user->temporaryPasswordExpired()) {
            $this->audit->log(AuditEvent::LoginFailed, false, $user, $email, ['reason' => 'temporary_password_expired']);

            throw ValidationException::withMessages([
                'email' => 'Votre mot de passe temporaire a expiré. Demandez à l\'administrateur de la GED de vous renvoyer une invitation.',
            ]);
        }

        $this->lockouts->clear($email);
        Auth::guard('web')->login($user);
        $user->forceFill(array_filter([
            'last_login_at' => now(),
            // Le mot de passe temporaire n'est parvenu qu'à l'adresse du compte : elle est vérifiée.
            'email_verified_at' => $user->must_change_password && $user->email_verified_at === null ? now() : null,
        ]))->saveQuietly();
        $this->audit->log(AuditEvent::LoginSucceeded, true, $user, $email);

        return $user;
    }

    /**
     * Empreinte calculée une seule fois puis gardée en cache (même algorithme et même coût
     * que les vrais mots de passe) : une adresse inconnue ne coûte pas un hachage de plus,
     * donc le temps de réponse ne révèle pas si le compte existe.
     */
    private function dummyHash(): string
    {
        $key = 'auth:dummy-hash:'.config('hashing.driver', 'bcrypt').':'.config('hashing.bcrypt.rounds', 12);

        return $this->dummyHash ??= Cache::rememberForever($key, fn () => Hash::make(Str::random(40)));
    }

    private function lockedMessage(CarbonInterface $until): string
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($until, true) / 60));

        return 'Trop de tentatives échouées : la connexion à ce compte est bloquée pendant '
            .LoginLockoutService::LOCK_MINUTES." minutes. Réessayez dans {$minutes} minute(s).";
    }
}
