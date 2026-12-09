<?php

namespace App\Services\Security;

use App\Models\LoginLockout;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Verrouillage après échecs consécutifs (règles A4, A5, A6).
 *
 * Deux compteurs par adresse e-mail (audit de sécurité du 09/12/2026) :
 * - par adresse e-mail ET adresse IP : 5 échecs bloquent la connexion depuis cette IP.
 *   Un tiers ne peut donc plus bloquer le compte d'un collègue depuis son propre poste ;
 * - par adresse e-mail seule, avec un plafond plus haut : une attaque répartie sur
 *   plusieurs IP finit aussi par bloquer le compte.
 *
 * Le même traitement s'applique aux adresses inconnues : la réponse ne révèle pas
 * si un compte existe. Adresses et IP ne sont conservées que sous forme d'empreinte.
 */
class LoginLockoutService
{
    public const MAX_ATTEMPTS = 5;

    /** Plafond tous postes confondus pour une même adresse. */
    public const GLOBAL_MAX_ATTEMPTS = 20;

    public const LOCK_MINUTES = 15;

    /**
     * Fin du verrouillage en cours, ou null si la connexion est permise.
     */
    public function lockedUntil(string $email, ?string $ip = null): ?CarbonInterface
    {
        $until = null;

        foreach (LoginLockout::query()->findMany($this->keys($email, $ip)) as $lockout) {
            if (! $lockout->locked_until) {
                continue;
            }

            if ($lockout->locked_until->isFuture()) {
                $until = $until === null || $lockout->locked_until->gt($until) ? $lockout->locked_until : $until;

                continue;
            }

            // Verrouillage terminé : le compteur repart de zéro.
            $lockout->delete();
        }

        return $until;
    }

    /**
     * Enregistre un échec. Retourne la fin du verrouillage si cet échec le déclenche.
     */
    public function recordFailure(string $email, ?string $ip = null): ?CarbonInterface
    {
        return DB::transaction(function () use ($email, $ip) {
            $account = LoginLockout::hashEmail($email);
            [$perIp, $global] = $this->keys($email, $ip);

            $until = null;
            foreach ([$perIp => self::MAX_ATTEMPTS, $global => self::GLOBAL_MAX_ATTEMPTS] as $key => $max) {
                $lockout = LoginLockout::query()->lockForUpdate()->find($key)
                    ?? new LoginLockout(['email_hash' => $key, 'failed_attempts' => 0]);

                $lockout->account_hash = $account;
                $lockout->failed_attempts++;

                if ($lockout->failed_attempts >= $max) {
                    $lockout->locked_until = now()->addMinutes(self::LOCK_MINUTES);
                    $until = $lockout->locked_until;
                }

                $lockout->save();
            }

            return $until;
        });
    }

    /**
     * Remet les compteurs de l'adresse à zéro, tous postes confondus
     * (connexion réussie, réinitialisation, déverrouillage par l'administrateur).
     */
    public function clear(string $email): void
    {
        $account = LoginLockout::hashEmail($email);

        LoginLockout::query()
            ->where(fn ($q) => $q->where('account_hash', $account)->orWhere('email_hash', $account))
            ->delete();
    }

    /**
     * Fin de verrouillage pour plusieurs adresses (liste des comptes de l'administration).
     * Un compte bloqué depuis au moins un poste apparaît verrouillé.
     *
     * @param  iterable<string>  $emails
     * @return array<string, CarbonInterface> clé : e-mail en minuscules
     */
    public function lockedUntilMany(iterable $emails): array
    {
        $byHash = [];
        foreach ($emails as $email) {
            $byHash[LoginLockout::hashEmail($email)] = mb_strtolower(trim($email));
        }

        if ($byHash === []) {
            return [];
        }

        $result = [];
        LoginLockout::query()
            ->whereIn('account_hash', array_keys($byHash))
            ->where('locked_until', '>', now())
            ->get()
            ->each(function (LoginLockout $l) use ($byHash, &$result) {
                $email = $byHash[$l->account_hash];
                if (! isset($result[$email]) || $l->locked_until->gt($result[$email])) {
                    $result[$email] = $l->locked_until;
                }
            });

        return $result;
    }

    /**
     * @return array{0: string, 1: string} [compteur adresse + IP, compteur global de l'adresse]
     */
    private function keys(string $email, ?string $ip): array
    {
        $ip ??= request()?->ip() ?? 'inconnue';

        return [
            hash('sha256', mb_strtolower(trim($email)).'|'.$ip),
            LoginLockout::hashEmail($email),
        ];
    }
}
