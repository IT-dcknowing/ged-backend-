<?php

namespace App\Http\Requests\Organisation;

use App\Support\DocumentTree;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Création d'un type de document (Paramètres, décision S1) : code définitif (sert au nommage,
 * sans « _ »), libellé, catégorie, rubrique de rangement ; l'espace découle de la rubrique.
 */
class StoreDocumentTypeRequest extends FormRequest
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
            'document_category_id' => ['required', 'integer', Rule::exists('document_categories', 'id')->where('company_id', $this->user()?->company_id)],
            // 02/12/2026 : généré à partir du nom (ex. FAC-01) s'il n'est pas fourni.
            'code' => ['nullable', 'string', 'regex:/^[A-Z0-9][A-Z0-9-]{1,9}$/', Rule::unique('document_types', 'code')->where('company_id', $this->user()?->company_id)],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'target' => ['required', 'string', Rule::in(array_column(DocumentTree::targets($this->user()?->company?->organizationType()), 'key'))],
            'requires_validation' => ['sometimes', 'boolean'],
            'validation_circuit_id' => ['sometimes', 'nullable', 'integer',
                Rule::exists('validation_circuits', 'id')->where('company_id', $this->user()?->company_id)],
            'cabinet_only' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => 'Code de 2 à 10 caractères : majuscules, chiffres et tirets, sans « _ » (séparateur du nommage).',
            'code.unique' => 'Ce code est déjà utilisé.',
            'target.in' => 'Choisissez la rubrique de rangement.',
            'document_category_id.exists' => 'Choisissez une catégorie.',
            'validation_circuit_id.exists' => 'Circuit de validation inconnu.',
        ];
    }
}
