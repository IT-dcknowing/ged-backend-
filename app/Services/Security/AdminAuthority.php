<?php

namespace App\Services\Security;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Limite de l'autorité d'un administrateur (audit de sécurité du 09/12/2026).
 *
 * Le Super Administrateur et l'Administrateur de compagnie gardent leurs pouvoirs. Un compte qui
 * a reçu par délégation le droit de gérer les comptes ou les habilitations ne peut ni attribuer,
 * ni gérer, ni accorder plus que ce qu'il détient lui-même : sinon il pouvait se créer un compte
 * Administrateur, ou prendre la main sur le compte d'un administrateur.
 */
class AdminAuthority
{
    public function __construct(private readonly CompanyRoleService $companyRoles) {}

    /**
     * Super Administrateur ou Administrateur de compagnie : autorité complète dans son périmètre.
     */
    public function isFullAdmin(User $actor): bool
    {
        return $actor->isPlatformAccount() || $actor->roleName() === RoleName::CompanyAdmin;
    }

    /**
     * Attribuer un groupe : uniquement s'il ne donne aucun droit que le compte n'a pas lui-même.
     */
    public function ensureCanAssignRole(User $actor, string $roleName, ?int $companyId, string $field = 'role'): void
    {
        if ($this->isFullAdmin($actor)) {
            return;
        }

        $role = Role::findByName($roleName, 'web');
        $granted = $this->rolePermissions($role, $companyId ?? (int) $actor->company_id);

        if ($roleName === RoleName::CompanyAdmin->value || array_diff($granted, $this->permissionsOf($actor)) !== []) {
            throw ValidationException::withMessages([
                $field => 'Vous ne pouvez pas attribuer ce groupe : il donne des droits que vous n\'avez pas vous-même.',
            ]);
        }
    }

    /**
     * Modifier, désactiver, réactiver, débloquer ou réinitialiser un compte : un compte délégué ne
     * gère que des comptes qui n'ont pas plus de droits que lui, et jamais un administrateur.
     */
    public function ensureCanManage(User $actor, User $target, string $field = 'user'): void
    {
        if ($this->isFullAdmin($actor)) {
            return;
        }

        if ($target->isPlatformAccount()
            || $target->roleName() === RoleName::CompanyAdmin
            || array_diff($this->permissionsOf($target), $this->permissionsOf($actor)) !== []) {
            throw ValidationException::withMessages([
                $field => 'Vous ne pouvez pas gérer ce compte : il a des droits que vous n\'avez pas vous-même.',
            ]);
        }
    }

    /**
     * Habilitations supplémentaires ou droits d'un groupe : un compte délégué n'accorde que des
     * permissions qu'il détient lui-même.
     *
     * @param  list<string>  $permissions
     */
    public function ensureCanGrant(User $actor, array $permissions, string $field = 'permissions'): void
    {
        if ($this->isFullAdmin($actor)) {
            return;
        }

        if (array_diff($permissions, $this->permissionsOf($actor)) !== []) {
            throw ValidationException::withMessages([
                $field => 'Vous ne pouvez accorder que des droits que vous détenez vous-même.',
            ]);
        }
    }

    /**
     * Changer l'adresse e-mail d'un Administrateur de compagnie : réservé au Super Administrateur
     * (l'adresse reçoit les mots de passe temporaires : la changer revient à prendre le compte).
     */
    public function ensureCanChangeEmail(User $actor, User $target, string $field = 'email'): void
    {
        if ($target->is($actor) || $actor->isPlatformAccount()) {
            return;
        }

        if ($target->roleName() === RoleName::CompanyAdmin) {
            throw ValidationException::withMessages([
                $field => 'L\'adresse e-mail d\'un Administrateur de compagnie ne peut être modifiée que par le Super Administrateur.',
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function permissionsOf(User $user): array
    {
        return $user->getAllPermissions()->pluck('name')->values()->all();
    }

    /**
     * Droits d'un groupe dans une organisation (adaptés par elle, sinon ceux du catalogue).
     *
     * @return list<string>
     */
    private function rolePermissions(Role $role, int $companyId): array
    {
        return $this->companyRoles->override($companyId, $role) ?? $role->permissions->pluck('name')->values()->all();
    }
}
