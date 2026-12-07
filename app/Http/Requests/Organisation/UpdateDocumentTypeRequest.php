<?php

namespace App\Http\Requests\Organisation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Modification d'un type (Paramètres, décision S1) : libellé, validation requise, activation.
 * Circuit de validation (07/12/2026, série 2, point 4) : un circuit de l'organisation, ou aucun.
 * Le code (nommage), la catégorie et la rubrique ne changent pas après la création (T5).
 */
class UpdateDocumentTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:3', 'max:120'],
            'requires_validation' => ['sometimes', 'boolean'],
            'validation_circuit_id' => ['sometimes', 'nullable', 'integer',
                Rule::exists('validation_circuits', 'id')->where('company_id', $this->user()?->company_id)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['validation_circuit_id.exists' => 'Circuit de validation inconnu.'];
    }
}
