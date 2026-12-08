<?php

namespace App\Http\Requests\Companies;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Création d'un Administrateur de compagnie par le Super Administrateur (étape A, M1).
 */
class StoreCompanyAdministratorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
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
        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            // Invitations (08/12/2026) : le mot de passe est toujours généré et envoyé par e-mail au
            // titulaire ; le Super Administrateur ne le choisit pas et ne peut pas dispenser de le changer.
            'password' => ['prohibited'],
            'must_change_password' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Saisissez le nom de l\'administrateur.',
            'email.required' => 'Saisissez l\'adresse e-mail de l\'administrateur.',
            'email.email' => 'Cette adresse e-mail n\'est pas valide.',
            'email.unique' => 'Un compte existe déjà avec cette adresse e-mail.',
            'password.prohibited' => 'Le mot de passe est généré automatiquement et envoyé par e-mail à l\'administrateur.',
            'must_change_password.prohibited' => 'Le changement du mot de passe temporaire est toujours exigé à la première connexion.',
        ];
    }
}
