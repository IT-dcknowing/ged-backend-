<?php

namespace App\Services\Security;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\User;
use App\Notifications\AccountCredentialsNotification;
use App\Services\Organisation\DepartmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Gestion des comptes par le Super Administrateur (règles B1, B2, E3, G1, G2).
 */
class UserAdministrationService
{
    public function __construct(
        private readonly PasswordService $passwords,
        private readonly SessionInvalidator $sessions,
        private readonly LoginLockoutService $lockouts,
        private readonly AuditLogger $audit,
        private readonly DepartmentService $departments,
        private readonly AccountInvitationService $invitations,
    ) {}

    /**
     * Crée un compte actif avec un mot de passe temporaire à changer à la première connexion.
     *
     * Invitations (08/12/2026) : le mot de passe est toujours généré (jamais choisi ni saisi par un
     * administrateur), haché, valable un temps limité, et envoyé par e-mail au titulaire avec son
     * adresse de connexion ; l'administrateur ne le voit jamais. Un échec d'envoi ne supprime pas le
     * compte : l'invitation reste « en échec » et peut être renvoyée.
     *
     * @param  array{name: string, email: string, role: string, department_id?: int|null, company_id?: int|null}  $data
     * @return array{0: User, 1: bool} le compte, et vrai si l'e-mail des identifiants est parti
     */
    public function create(array $data, User $actor): array
    {
        $temporary = $this->passwords->generateTemporary();

        $user = DB::transaction(function () use ($data, $actor, $temporary) {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'department_id' => $data['department_id'] ?? null,
                'is_active' => true,
            ]);
            // Étape A : compagnie choisie par le Super Administrateur, sinon celle de l'administrateur ;
            // un Super Administrateur reste sans compagnie.
            $user->company_id = $data['role'] === RoleName::SuperAdmin->value
                ? null
                : ($actor->isPlatformAccount() ? ($data['company_id'] ?? null) : $actor->company_id);
            $user->forceFill([
                'created_by' => $actor->id,
                'password' => $temporary,
                'must_change_password' => true,
                'password_changed_at' => now(),
                'temporary_password_expires_at' => PasswordService::temporaryExpiry(),
                'invitation_status' => User::INVITATION_PENDING,
            ])->save();
            $user->syncRoles([$data['role']]);
            $this->passwords->recordCurrent($user);

            return $user;
        });

        $lock = $this->invitations->reserve($user);

        try {
            $sent = $this->invitations->send($user, $temporary, AccountCredentialsNotification::CREATED);
        } finally {
            $lock->release();
        }

        // Jamais le mot de passe : seulement le résultat de l'envoi.
        $this->audit->log(AuditEvent::UserCreated, true, $user, details: array_filter([
            'role' => $data['role'],
            'password' => 'generated',
            'must_change_password' => true,
            'credentials_sent' => $sent,
            'invitation_error' => $user->invitation_error,
        ], fn ($value) => $value !== null), actor: $actor);

        return [$user->fresh(['department']), $sent];
    }

    /**
     * @param  array{name?: string, email?: string, role?: string, department_id?: int|null}  $data
     */
    public function update(User $user, array $data, User $actor): User
    {
        $previousRole = $user->roleName()?->value;
        $newRole = $data['role'] ?? $previousRole;
        $roleChanged = $newRole !== $previousRole;

        // Étape B (M4) : le compte principal n'est modifié que par lui-même, et ne change jamais de rôle.
        $this->ensurePrimaryIsProtected($user, $actor, 'user', 'modifier');

        if ($roleChanged && $user->is_primary) {
            throw ValidationException::withMessages([
                'role' => 'Le compte Super Administrateur principal garde toujours son rôle.',
            ]);
        }

        // Un administrateur ne modifie pas son propre rôle : il perdrait ses droits et sa session en cours.
        if ($roleChanged && $user->is($actor)) {
            throw ValidationException::withMessages([
                'role' => 'Vous ne pouvez pas modifier votre propre rôle. Demandez-le à un autre administrateur.',
            ]);
        }

        DB::transaction(function () use ($user, $data, $roleChanged, $newRole) {
            if ($roleChanged && $user->is_active) {
                $this->ensureAnotherActiveAdminExists($user, 'role', 'Impossible de retirer ce rôle');
            }

            $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'department_id'])))->save();

            if ($roleChanged) {
                $user->syncRoles([$newRole]);
            }
        });

        $changes = array_keys(array_intersect_key($data, array_flip(['name', 'email', 'department_id'])));
        $details = ['fields' => $changes];

        if ($roleChanged) {
            $details['role'] = ['from' => $previousRole, 'to' => $newRole];
            // Les droits changent : l'utilisateur doit se reconnecter (règle E3).
            $details['sessions_closed'] = $this->sessions->forUser($user);
        }

        $this->audit->log(AuditEvent::UserUpdated, true, $user, details: $details, actor: $actor);

        // D4 : un responsable de département qui change de rôle ou de département perd sa désignation.
        if ($roleChanged || in_array('department_id', $changes, true)) {
            $this->departments->releaseIneligibleManagership($user, $actor);
        }

        return $user->fresh(['department']);
    }

    public function deactivate(User $user, User $actor): User
    {
        if ($user->is($actor)) {
            throw ValidationException::withMessages([
                'user' => 'Vous ne pouvez pas désactiver votre propre compte.',
            ]);
        }

        // Étape B (M4) : le compte principal n'est jamais désactivé.
        if ($user->is_primary) {
            throw ValidationException::withMessages([
                'user' => 'Le compte Super Administrateur principal ne peut pas être désactivé.',
            ]);
        }

        DB::transaction(function () use ($user) {
            if ($user->is_active) {
                $this->ensureAnotherActiveAdminExists($user, 'user', 'Impossible de désactiver ce compte');
            }

            $user->forceFill(['is_active' => false])->save();
        });

        $closed = $this->sessions->forUser($user);
        $this->audit->log(AuditEvent::UserDeactivated, true, $user, details: ['sessions_closed' => $closed], actor: $actor);

        // D4 : un compte désactivé ne peut plus être responsable de département.
        $this->departments->releaseIneligibleManagership($user, $actor);

        return $user->fresh(['department']);
    }

    public function activate(User $user, User $actor): User
    {
        $user->forceFill(['is_active' => true])->save();
        $this->audit->log(AuditEvent::UserActivated, true, $user, actor: $actor);

        return $user->fresh(['department']);
    }

    /**
     * Renvoyer l'invitation : nouveau mot de passe temporaire (l'ancien ne fonctionne plus), sessions
     * fermées, verrouillage levé, changement obligatoire. Envoyé par e-mail au titulaire, jamais
     * renvoyé à l'administrateur. Refusé si un envoi est en cours ou vient d'avoir lieu.
     *
     * @return bool vrai si l'e-mail est parti
     */
    public function resetPassword(User $user, User $actor): bool
    {
        $this->ensurePrimaryIsProtected($user, $actor, 'user', 'réinitialiser le mot de passe de');

        $lock = $this->invitations->reserve($user);

        try {
            $temporary = $this->passwords->generateTemporary();
            $this->passwords->setPassword($user, $temporary, mustChange: true);
            $closed = $this->sessions->forUser($user);
            $this->lockouts->clear($user->email);

            $sent = $this->invitations->send($user, $temporary, AccountCredentialsNotification::RESET);
        } finally {
            $lock->release();
        }

        $this->audit->log(AuditEvent::UserPasswordReset, true, $user, details: array_filter([
            'sessions_closed' => $closed,
            'credentials_sent' => $sent,
            'invitation_error' => $user->invitation_error,
        ], fn ($value) => $value !== null), actor: $actor);

        return $sent;
    }

    public function unlock(User $user, User $actor): void
    {
        $this->lockouts->clear($user->email);
        $this->audit->log(AuditEvent::UserUnlocked, true, $user, actor: $actor);
    }

    /**
     * Étape B (M4) : le compte principal transmet lui-même ce statut à un autre Super Administrateur
     * actif, après confirmation de son mot de passe. Il existe donc toujours un compte principal actif.
     */
    public function transferPrimary(User $actor, User $target, string $currentPassword): User
    {
        if (! $actor->is_primary) {
            throw ValidationException::withMessages([
                'user' => 'Seul le compte Super Administrateur principal peut transmettre ce statut.',
            ]);
        }

        if (! Hash::check($currentPassword, $actor->password)) {
            throw ValidationException::withMessages(['current_password' => 'Le mot de passe saisi est incorrect.']);
        }

        if ($target->is($actor) || ! $target->is_active || ! $target->isSuperAdmin() || ! $target->isPlatformAccount()) {
            throw ValidationException::withMessages([
                'user' => 'Le statut de compte principal ne peut être transmis qu\'à un autre Super Administrateur actif.',
            ]);
        }

        DB::transaction(function () use ($actor, $target) {
            $actor->forceFill(['is_primary' => false])->save();
            $target->forceFill(['is_primary' => true])->save();
        });

        $this->audit->log(AuditEvent::PrimaryTransferred, true, $target, details: [
            'from' => ['id' => $actor->id, 'email' => $actor->email],
            'to' => ['id' => $target->id, 'email' => $target->email],
        ], actor: $actor);

        return $target->fresh(['department', 'company']);
    }

    /**
     * Le compte principal n'est jamais modifié par un autre compte, même Super Administrateur.
     */
    private function ensurePrimaryIsProtected(User $user, User $actor, string $field, string $action): void
    {
        if ($user->is_primary && ! $user->is($actor)) {
            throw ValidationException::withMessages([
                $field => "Le compte Super Administrateur principal est protégé : vous ne pouvez pas {$action} ce compte.",
            ]);
        }
    }

    /**
     * Règle G2, étendue à l'étape A : il reste toujours au moins un Super Administrateur actif sur la
     * plateforme, et au moins un Administrateur de compagnie actif dans chaque compagnie.
     * Appelée dans une transaction : les comptes concernés sont verrouillés pour que deux actions
     * simultanées ne puissent pas toutes deux réussir.
     */
    private function ensureAnotherActiveAdminExists(User $user, string $field, string $action): void
    {
        $role = $user->roleName();

        if ($role === RoleName::SuperAdmin) {
            $others = User::role(RoleName::SuperAdmin->value)
                ->where('is_active', true)
                ->whereKeyNot($user->getKey())
                ->lockForUpdate()
                ->count();
            $message = "{$action} : il doit toujours rester au moins un Super Administrateur actif.";
        } elseif ($role === RoleName::CompanyAdmin) {
            $others = User::role(RoleName::CompanyAdmin->value)
                ->where('company_id', $user->company_id)
                ->where('is_active', true)
                ->whereKeyNot($user->getKey())
                ->lockForUpdate()
                ->count();
            $message = "{$action} : il doit toujours rester au moins un Administrateur de compagnie actif dans cette compagnie.";
        } else {
            return;
        }

        if ($others === 0) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
