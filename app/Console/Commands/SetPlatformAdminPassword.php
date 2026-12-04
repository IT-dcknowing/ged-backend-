<?php

namespace App\Console\Commands;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\LoginLockout;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\Security\AuditLogger;
use App\Services\Security\PasswordService;
use App\Services\Security\SessionInvalidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;

/**
 * Accès du Super Administrateur de la plateforme (02/12/2026) : définit le mot de passe d'un compte
 * Super Administrateur EXISTANT, saisi par son titulaire dans le terminal du serveur.
 *
 * - Le mot de passe est saisi masqué : il n'apparaît ni à l'écran, ni dans l'historique du terminal,
 *   ni dans les journaux, ni dans le dépôt Git.
 * - Mêmes règles que l'application : complexité et mots de passe déjà utilisés refusés.
 * - Le compte est déverrouillé, ses autres sessions sont fermées, l'action est journalisée.
 * - Aucun compte n'est créé (premier compte : ged:create-admin).
 */
class SetPlatformAdminPassword extends Command
{
    protected $signature = 'ged:admin-password {email : Adresse du compte Super Administrateur}';

    protected $description = 'Définit le mot de passe d\'un compte Super Administrateur existant (saisie masquée)';

    public function handle(PasswordService $passwords, SessionInvalidator $sessions, AuditLogger $audit): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! $user->hasRole(RoleName::SuperAdmin->value)) {
            $this->components->error('Aucun compte Super Administrateur avec cette adresse. Premier compte : php artisan ged:create-admin.');

            return self::FAILURE;
        }

        $secret = password(
            label: 'Nouveau mot de passe',
            required: true,
            validate: fn (string $value) => Validator::make(['password' => $value], ['password' => [new StrongPassword($user)]])
                ->errors()->first('password') ?: null,
            hint: '8 caractères minimum, avec au moins une majuscule, une minuscule et un chiffre.',
        );

        if (password(label: 'Confirmez le mot de passe', required: true) !== $secret) {
            $this->components->error('Les deux mots de passe ne correspondent pas.');

            return self::FAILURE;
        }

        $passwords->setPassword($user, $secret, false);
        $user->forceFill(['is_active' => true])->save();
        LoginLockout::query()->whereKey(LoginLockout::hashEmail($email))->delete();
        $closed = $sessions->forUser($user);

        $audit->log(AuditEvent::PlatformAdminPasswordSet, true, $user, details: ['sessions_closed' => $closed, 'canal' => 'ligne de commande']);

        $this->components->info("Mot de passe enregistré pour {$email}. Vous pouvez vous connecter.");

        return self::SUCCESS;
    }
}
