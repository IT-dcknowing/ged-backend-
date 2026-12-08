<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Profil de l'utilisateur connecté.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            // Profil (08/12/2026) : photo, téléphone et fonction renseignés par le titulaire.
            'photo_url' => $this->photoUrl(),
            'phone' => $this->phone,
            'job_title' => $this->job_title,
            'created_at' => $this->created_at?->toIso8601String(),
            // Portée : cabinet, departement ou nominatif (affichage des modules selon le périmètre).
            'role' => $this->roleKey() ? ['key' => $this->roleKey(), 'label' => $this->roleLabel(), 'scope' => $this->roleScope()] : null,
            'permissions' => $this->getAllPermissions()->pluck('name')->sort()->values(),
            'department' => $this->department ? [
                'id' => $this->department->id,
                'code' => $this->department->code,
                'name' => $this->department->name,
            ] : null,
            // Étape A : compagnie du compte, affichée dans l'en-tête ; null pour un compte de la plateforme.
            'company' => $this->company ? [
                'id' => $this->company->id,
                'code' => $this->company->code,
                'name' => $this->company->name,
                // Fiche d'identité (02/12/2026) : appellation courte affichée dans l'en-tête.
                'short_name' => $this->company->short_name,
                // Étape C : logo affiché dans l'espace de la compagnie ; null sans logo.
                'logo_url' => $this->company->ownLogoUrl(),
                // Nature de l'organisation (02/12/2026) : l'interface n'affiche que ses modules.
                'type' => $this->company->organizationType()->value,
                'modules' => $this->company->organizationType()->modules(),
                'internal_space_label' => $this->company->organizationType()->internalSpaceLabel(),
            ] : null,
            'is_primary' => (bool) $this->is_primary,
            'must_change_password' => (bool) $this->must_change_password,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            // Déconnexion après inactivité (règle E1), en minutes : l'interface s'y cale.
            'session_idle_minutes' => (int) config('session.lifetime'),
        ];
    }
}
