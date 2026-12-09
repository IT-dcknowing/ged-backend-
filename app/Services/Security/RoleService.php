<?php

namespace App\Services\Security;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\User;
use App\Support\CodeGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Groupes d'utilisateurs (rôles) et habilitations supplémentaires (étape D, décision M3).
 *
 * - Catalogue commun, géré par le Super Administrateur de la plateforme (roles.manage).
 * - Rôles système : code figé, portée figée ; le Super Administrateur et l'Administrateur de
 *   compagnie gardent des droits verrouillés (protection du compte principal, M4).
 * - Une permission de plateforme n'est jamais donnée à un groupe ni à un compte de compagnie.
 */
class RoleService
{
    public const SCOPES = [
        'cabinet' => 'Toute la compagnie',
        'departement' => 'Son département',
        'nominatif' => 'Accès nominatifs uniquement',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AdminAuthority $authority,
    ) {}

    /**
     * @param  array{key?: string|null, label: string, description?: string|null, scope: string, permissions?: list<string>}  $data
     */
    public function create(array $data, User $actor): Role
    {
        $permissions = $this->companyPermissions($data['permissions'] ?? []);
        $data['key'] = filled($data['key'] ?? null)
            ? (string) $data['key']
            : CodeGenerator::next($data['label'], fn (string $c) => Role::query()->where('name', $c)->exists());

        $role = DB::transaction(function () use ($data, $permissions) {
            $role = Role::create(['name' => $data['key'], 'guard_name' => 'web']);
            $role->forceFill([
                'label' => $data['label'],
                'description' => $data['description'] ?? null,
                'is_system' => false,
                'scope' => $data['scope'],
            ])->save();
            $role->syncPermissions($permissions);

            return $role;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->audit->log(AuditEvent::RoleCreated, true, details: [
            'role' => $role->name,
            'scope' => $role->scope,
            'permissions' => $permissions,
        ], actor: $actor);

        return $role;
    }

    /**
     * @param  array{label?: string, description?: string|null, scope?: string, permissions?: list<string>}  $data
     */
    public function update(Role $role, array $data, User $actor): Role
    {
        $system = RoleName::tryFrom($role->name);

        if (array_key_exists('permissions', $data) && $system?->hasLockedPermissions()) {
            throw ValidationException::withMessages([
                'permissions' => 'Les droits de ce groupe sont verrouillés et ne se modifient pas.',
            ]);
        }

        if (array_key_exists('scope', $data) && $role->is_system && $data['scope'] !== $role->scope) {
            throw ValidationException::withMessages([
                'scope' => 'La portée d\'un groupe système ne se modifie pas.',
            ]);
        }

        $before = $role->permissions->pluck('name')->sort()->values()->all();

        DB::transaction(function () use ($role, $data) {
            $role->forceFill(array_intersect_key($data, array_flip(['label', 'description', 'scope'])))->save();

            if (array_key_exists('permissions', $data)) {
                $role->syncPermissions($this->companyPermissions($data['permissions'], $role));
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $after = $role->fresh('permissions')->permissions->pluck('name')->sort()->values()->all();
        $this->audit->log(AuditEvent::RoleUpdated, true, details: [
            'role' => $role->name,
            'fields' => array_keys(array_intersect_key($data, array_flip(['label', 'description', 'scope']))),
            'added' => array_values(array_diff($after, $before)),
            'removed' => array_values(array_diff($before, $after)),
        ], actor: $actor);

        return $role->fresh('permissions');
    }

    /**
     * Supprime un groupe créé sur la plateforme. Un rôle système ne se supprime jamais. Ses membres
     * (toutes compagnies confondues) sont d'abord déplacés dans le groupe de remplacement choisi
     * (02/12/2026), pour ne laisser aucun compte sans groupe.
     */
    public function delete(Role $role, User $actor, ?string $replacement = null): void
    {
        if ($role->is_system || RoleName::tryFrom($role->name) !== null) {
            throw ValidationException::withMessages([
                'role' => 'Un groupe système ne se supprime pas.',
            ]);
        }

        $members = User::role($role->name)->get();
        $target = null;

        if ($members->isNotEmpty()) {
            $target = $replacement !== null ? Role::query()->where('guard_name', 'web')->where('name', $replacement)->first() : null;

            if ($target === null) {
                throw ValidationException::withMessages([
                    'replacement' => "Ce groupe a {$members->count()} membre(s) : choisissez le groupe qui les accueillera.",
                ]);
            }
            if ($target->is($role) || RoleName::tryFrom($target->name)?->isPlatformRole()) {
                throw ValidationException::withMessages([
                    'replacement' => 'Choisissez un autre groupe d\'organisation pour accueillir les membres.',
                ]);
            }
        }

        $details = [
            'role' => $role->name,
            'label' => $role->label,
            'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
            'members_moved' => $members->count(),
            'replacement' => $target?->name,
        ];

        DB::transaction(function () use ($role, $members, $target) {
            foreach ($members as $member) {
                $member->syncRoles([$target->name]);
            }
            $role->delete();
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->audit->log(AuditEvent::RoleDeleted, true, details: $details, actor: $actor);
    }

    /**
     * Habilitations supplémentaires d'un compte : permissions données en plus de celles de son groupe.
     *
     * @param  list<string>  $permissions
     */
    public function syncUserPermissions(User $user, array $permissions, User $actor): User
    {
        if ($user->isPlatformAccount()) {
            throw ValidationException::withMessages([
                'user' => 'Un compte de la plateforme ne reçoit pas d\'habilitation supplémentaire.',
            ]);
        }

        // Personne ne s'attribue lui-même des droits (04/12/2026) : l'interface le masquait déjà, le
        // serveur le refuse aussi (sinon un Administrateur pouvait s'ouvrir les espaces restreints).
        if ($user->is($actor)) {
            throw ValidationException::withMessages([
                'user' => 'Vous ne pouvez pas modifier vos propres habilitations.',
            ]);
        }

        // Audit de sécurité (09/12/2026) : un compte délégué n'accorde que des droits qu'il détient,
        // et seulement à un compte qui n'en a pas plus que lui.
        $this->authority->ensureCanManage($actor, $user);
        $this->authority->ensureCanGrant($actor, $this->companyPermissions($permissions));

        $before = $user->getDirectPermissions()->pluck('name')->sort()->values()->all();
        // Droits du groupe dans l'organisation du compte (adaptés par son Administrateur, 02/12/2026).
        $fromRole = $user->getPermissionsViaRoles()->pluck('name')->all();
        // Seules les permissions que le groupe ne donne pas déjà sont enregistrées.
        $extra = array_values(array_diff($this->companyPermissions($permissions), $fromRole));

        // Base pas encore mise à jour après un déploiement (permission ajoutée au catalogue mais absente
        // de la table) : la permission, déjà validée contre le catalogue, est créée au lieu d'une erreur 500.
        foreach ($extra as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $user->syncPermissions($extra);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $after = collect($extra)->sort()->values()->all();
        $this->audit->log(AuditEvent::UserPermissionsUpdated, true, $user, details: [
            'added' => array_values(array_diff($after, $before)),
            'removed' => array_values(array_diff($before, $after)),
        ], actor: $actor);

        return $user->fresh(['roles', 'permissions']);
    }

    /**
     * Garde les permissions connues, sans celles de la plateforme (sauf pour le rôle Super Administrateur).
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function companyPermissions(array $permissions, ?Role $role = null): array
    {
        $platformRole = $role !== null && RoleName::tryFrom($role->name)?->isPlatformRole();

        foreach ($permissions as $name) {
            $permission = PermissionName::tryFrom($name);

            if ($permission === null) {
                throw ValidationException::withMessages(['permissions' => "Permission inconnue : {$name}."]);
            }

            if ($permission->isPlatformOnly() && ! $platformRole) {
                throw ValidationException::withMessages([
                    'permissions' => "La permission « {$permission->label()} » est réservée à la plateforme.",
                ]);
            }
        }

        return array_values(array_unique($permissions));
    }
}
