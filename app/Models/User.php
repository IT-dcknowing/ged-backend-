<?php

namespace App\Models;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Scopes\CompanyScope;
use App\Notifications\ResetPasswordNotification;
use App\Services\Security\CompanyRoleService;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'department_id', 'company_id', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    use HasRoles {
        hasPermissionViaRole as protected catalogueHasPermissionViaRole;
        getPermissionsViaRoles as protected catalogueGetPermissionsViaRoles;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'temporary_password_expires_at' => 'datetime',
            'invitation_sent_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'is_primary' => 'boolean',
        ];
    }

    /** Photo de profil (08/12/2026) : adresse servie par l'API, qui change avec la photo ; null sans photo. */
    public function photoUrl(): ?string
    {
        return $this->photo_path ? '/api/v1/users/'.$this->id.'/photo?v='.substr(sha1($this->photo_path), 0, 10) : null;
    }

    /** Invitation (08/12/2026) : e-mail des identifiants en cours d'envoi, envoyé ou en échec. */
    public const INVITATION_PENDING = 'en_attente';

    public const INVITATION_SENT = 'envoyee';

    public const INVITATION_FAILED = 'echec';

    /** États calculés : mot de passe temporaire expiré, ou remplacé par le titulaire. */
    public const INVITATION_EXPIRED = 'expiree';

    public const INVITATION_ACCEPTED = 'acceptee';

    /** Mot de passe temporaire encore à changer et dont la validité est dépassée. */
    public function temporaryPasswordExpired(): bool
    {
        return $this->must_change_password
            && $this->temporary_password_expires_at !== null
            && $this->temporary_password_expires_at->isPast();
    }

    /**
     * État de l'invitation montré à l'administrateur ; null pour un compte créé avant leur suivi.
     */
    public function invitationState(): ?string
    {
        if ($this->invitation_status === null) {
            return null;
        }

        if (! $this->must_change_password) {
            return self::INVITATION_ACCEPTED;
        }

        return $this->temporaryPasswordExpired() ? self::INVITATION_EXPIRED : $this->invitation_status;
    }

    /**
     * Adresses e-mail toujours enregistrées en minuscules.
     */
    public function setEmailAttribute(string $value): void
    {
        $this->attributes['email'] = mb_strtolower(trim($value));
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        // Le département d'un compte est toujours dans sa compagnie : il reste lisible par le Super Administrateur.
        return $this->belongsTo(Department::class)->withoutGlobalScope(CompanyScope::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<PasswordHistory, $this>
     */
    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class);
    }

    /**
     * Rôle unique de l'utilisateur (un profil par compte, cahier des charges section 6).
     */
    public function roleName(): ?RoleName
    {
        $name = $this->getRoleNames()->first();

        return $name ? RoleName::tryFrom($name) : null;
    }

    /**
     * Enregistrement du rôle du compte (rôle système ou créé depuis l'interface, étape D).
     */
    public function roleRecord(): ?Role
    {
        return $this->roles->first();
    }

    /**
     * Droits du groupe dans l'organisation du compte (02/12/2026) : ceux adaptés par son
     * Administrateur s'il y en a, sinon ceux du catalogue commun.
     *
     * @return list<string>|null null : le groupe garde les droits du catalogue
     */
    public function organizationRolePermissions(): ?array
    {
        $role = $this->company_id ? $this->roleRecord() : null;

        return $role ? app(CompanyRoleService::class)->override((int) $this->company_id, $role) : null;
    }

    protected function hasPermissionViaRole(Permission $permission): bool
    {
        $override = $this->organizationRolePermissions();

        return $override === null
            ? $this->catalogueHasPermissionViaRole($permission)
            : in_array($permission->name, $override, true);
    }

    public function getPermissionsViaRoles(): Collection
    {
        $override = $this->organizationRolePermissions();

        if ($override === null) {
            return $this->catalogueGetPermissionsViaRoles();
        }

        return Permission::query()->where('guard_name', 'web')->whereIn('name', $override)->get()->sort()->values();
    }

    /** Code du rôle (ex. « collaborateur »), y compris pour un rôle créé depuis l'interface. */
    public function roleKey(): ?string
    {
        return $this->roleRecord()?->name;
    }

    /** Libellé affiché du rôle. */
    public function roleLabel(): ?string
    {
        $role = $this->roleRecord();

        return $role ? ($role->label ?? RoleName::tryFrom($role->name)?->label() ?? $role->name) : null;
    }

    /**
     * Portée du rôle (étape D) : « cabinet » (toute la compagnie), « departement » ou « nominatif ».
     */
    public function roleScope(): string
    {
        $role = $this->roleRecord();

        return $role?->scope ?? $this->roleName()?->scope() ?? 'nominatif';
    }

    /** Vrai si le compte voit toute sa compagnie (jamais pour un compte de la plateforme). */
    public function hasCompanyWideScope(): bool
    {
        return ! $this->isPlatformAccount() && $this->roleScope() === 'cabinet';
    }

    /** Vrai si le compte est limité à son département. */
    public function hasDepartmentScope(): bool
    {
        return ! $this->isPlatformAccount() && $this->roleScope() === 'departement';
    }

    public function isSuperAdmin(): bool
    {
        return $this->roleName() === RoleName::SuperAdmin;
    }

    /**
     * Compte global de la plateforme : il n'appartient à aucune compagnie (M1).
     */
    public function isPlatformAccount(): bool
    {
        return $this->company_id === null;
    }

    /**
     * Vrai si le compte appartient à une compagnie désactivée (connexion refusée, étape A).
     */
    public function belongsToInactiveCompany(): bool
    {
        return $this->company_id !== null && ! ($this->company?->is_active ?? false);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    /**
     * L'organisation du compte dispose-t-elle de ce module (02/12/2026) ? Compte de la plateforme : non.
     */
    public function hasOrganizationModule(string $module): bool
    {
        return (bool) $this->company?->hasModule($module);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Vérifie si cet utilisateur peut déléguer une opération à un autre utilisateur.
     * Reprise complète prévue à l'étape F (délégations) ; seule la vérification de compagnie est fiabilisée ici.
     */
    public function canDelegateTo(User $delegateUser, string $operation): bool
    {
        // 1. Vérifier que l'utilisateur a la permission de créer des délégations
        if (! $this->can(PermissionName::DelegationCreate->value)) {
            return false;
        }

        // 2. Délégant et délégataire de la même compagnie (aucun accès entre compagnies, M2).
        if ($this->company_id === null || (int) $delegateUser->company_id !== (int) $this->company_id) {
            return false;
        }

        // 3. Vérifier que le destinataire a l'habilitation pour cette opération
        //    On utilise la méthode can() de Spatie (via la trait HasRoles)
        //    L'opération correspond à une permission dans RoleName::permissions()
        if (! $delegateUser->can($operation)) {
            return false;
        }

        return true;
    }

    /**
     * Lien de réinitialisation pointant vers l'application React, message en français.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
