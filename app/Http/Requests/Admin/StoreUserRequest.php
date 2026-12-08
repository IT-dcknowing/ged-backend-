<?php

namespace App\Http\Requests\Admin;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Création d'un compte (lot 1.2 ; étape A : deux niveaux d'administration).
 *
 * - Administrateur de compagnie : le compte est créé dans sa compagnie, jamais avec le rôle Super Administrateur.
 * - Super Administrateur (plateforme) : il choisit la compagnie ; un Super Administrateur n'a pas de compagnie.
 */
class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionName::UsersManage->value);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $platform = $this->user()?->isPlatformAccount() ?? false;
        $creatingSuperAdmin = $this->input('role') === RoleName::SuperAdmin->value;

        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => [
                'required',
                Rule::exists('roles', 'name')->where('guard_name', 'web'),
                // Seul le Super Administrateur crée un autre Super Administrateur.
                Rule::notIn($platform ? [] : [RoleName::SuperAdmin->value]),
            ],
            'company_id' => $platform && ! $creatingSuperAdmin
                ? ['required', 'integer', Rule::exists('compagnies', 'id')->where('is_active', true)]
                : ['prohibited'],
            'department_id' => ['nullable', 'integer', $this->departmentRule()],
            // Invitations (08/12/2026) : le mot de passe est toujours généré et envoyé au titulaire.
            'password' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => 'Un compte existe déjà avec cette adresse e-mail.',
            'role.not_in' => 'Ce rôle est réservé au Super Administrateur de la plateforme.',
            'company_id.required' => 'Sélectionnez la compagnie du compte.',
            'company_id.exists' => 'Cette compagnie n\'existe pas ou est désactivée.',
            'company_id.prohibited' => $this->user()?->isPlatformAccount()
                ? 'Un Super Administrateur n\'appartient à aucune compagnie.'
                : 'La compagnie du compte est celle de votre compte.',
            'department_id.exists' => 'Ce département n\'existe pas dans cette compagnie ou est désactivé.',
            'password.prohibited' => 'Le mot de passe est généré automatiquement et envoyé par e-mail à la personne.',
        ];
    }

    /**
     * Compagnie du futur compte : celle choisie par le Super Administrateur, sinon celle de l'administrateur.
     */
    public function targetCompanyId(): ?int
    {
        if ($this->input('role') === RoleName::SuperAdmin->value) {
            return null;
        }

        $id = $this->user()?->isPlatformAccount() ? $this->input('company_id') : $this->user()?->company_id;

        return $id === null ? null : (int) $id;
    }

    private function departmentRule(): Exists
    {
        return Rule::exists('departments', 'id')
            ->where('is_active', true)
            ->where('company_id', $this->targetCompanyId() ?? 0);
    }
}
