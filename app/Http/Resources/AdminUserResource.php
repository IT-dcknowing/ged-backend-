<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\Security\AccountInvitationService;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Compte tel que vu par l'administration. N'expose jamais le mot de passe ni son historique.
 *
 * @mixin User
 */
class AdminUserResource extends JsonResource
{
    /**
     * @param  CarbonInterface|null  $lockedUntil  fin du verrouillage de connexion, calculée par l'appelant
     */
    public function __construct($resource, private readonly ?CarbonInterface $lockedUntil = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->roleKey() ? ['key' => $this->roleKey(), 'label' => $this->roleLabel()] : null,
            'department' => $this->department ? [
                'id' => $this->department->id,
                'code' => $this->department->code,
                'name' => $this->department->name,
            ] : null,
            'company' => $this->company ? [
                'id' => $this->company->id,
                'code' => $this->company->code,
                'name' => $this->company->name,
            ] : null,
            'is_active' => (bool) $this->is_active,
            'is_primary' => (bool) $this->is_primary,
            // Étape D : habilitations supplémentaires (permissions données en plus du groupe).
            'extra_permissions' => $this->getDirectPermissions()->pluck('name')->sort()->values(),
            'must_change_password' => (bool) $this->must_change_password,
            'locked_until' => $this->lockedUntil?->toIso8601String(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'password_changed_at' => $this->password_changed_at?->toIso8601String(),
            // Invitation (08/12/2026) : état de l'e-mail des identifiants, jamais le mot de passe.
            'invitation' => self::invitation($this->resource),
            'created_at' => $this->created_at?->toIso8601String(),
            // Administrateur à l'origine du compte ; null pour un compte créé en ligne de commande.
            'created_by' => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null,
        ];
    }

    /**
     * État de l'invitation : en attente, envoyée, échec (avec sa cause), expirée ou acceptée ; null
     * pour un compte créé avant le suivi des invitations.
     *
     * @return array{status: string, label: string, sent_at: string|null, expires_at: string|null, error: string|null}|null
     */
    public static function invitation(User $user): ?array
    {
        $state = $user->invitationState();

        if ($state === null) {
            return null;
        }

        return [
            'status' => $state,
            'label' => match ($state) {
                User::INVITATION_PENDING => 'Invitation en attente',
                User::INVITATION_SENT => 'Invitation envoyée',
                User::INVITATION_FAILED => 'Invitation non envoyée',
                User::INVITATION_EXPIRED => 'Invitation expirée',
                default => 'Invitation acceptée',
            },
            'sent_at' => $user->invitation_sent_at?->toIso8601String(),
            'expires_at' => $user->must_change_password ? $user->temporary_password_expires_at?->toIso8601String() : null,
            'error' => $state === User::INVITATION_FAILED && $user->invitation_error !== null
                ? (AccountInvitationService::ERRORS[$user->invitation_error] ?? AccountInvitationService::ERRORS['unknown'])
                : null,
        ];
    }
}
