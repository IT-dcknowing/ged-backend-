<?php

namespace App\Http\Requests\Departments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Création d'un département (décision D7 pour le code). Le droit est vérifié par DepartmentPolicy.
 */
class StoreDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => mb_strtoupper(trim($this->input('code')))]);
        }

        if (is_string($this->input('name'))) {
            $this->merge(['name' => preg_replace('/\s+/u', ' ', trim($this->input('name')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // 02/12/2026 : généré à partir du nom (ex. TRA-01) s'il n'est pas fourni.
            'code' => ['nullable', 'string', 'min:2', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('departments', 'code')->where('company_id', $this->user()?->company_id)],
            'name' => ['required', 'string', 'min:2', 'max:120', 'not_regex:/[\/\\\\]/', 'not_regex:/[\x00-\x1F\x7F]/', Rule::unique('departments', 'name')->where('company_id', $this->user()?->company_id)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => 'Le code ne peut contenir que des lettres majuscules, des chiffres et des tirets (ex. DEP-01).',
            'code.unique' => 'Un département utilise déjà ce code.',
            'name.unique' => 'Un département porte déjà ce nom.',
            'name.not_regex' => 'Le nom ne peut contenir ni barre oblique (/ ou \\), ni caractère de contrôle.',
        ];
    }
}
