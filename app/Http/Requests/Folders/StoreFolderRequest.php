<?php

namespace App\Http\Requests\Folders;

use App\Enums\PermissionName;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Création d'un dossier libre (lot 2.2).
 *
 * Le parent et la profondeur sont contrôlés par FolderPolicy et FolderService.
 */
class StoreFolderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionName::FoldersCreate->value);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Sans parent : rubrique de premier niveau de l'Espace Cabinet (space=cabinet, décision D1).
            'parent_id' => ['required_unless:space,cabinet', 'nullable', 'integer', 'exists:folders,id'],
            'space' => ['nullable', 'in:cabinet'],
            // Rubrique de premier niveau (07/12/2026) : ouverte à tous ou restreinte.
            'access_level' => ['nullable', 'in:tous,restreint'],
            'name' => ['required', 'string', 'min:1', 'max:120', 'not_regex:/[\/\\\\]/', 'not_regex:/[\x00-\x1F\x7F]/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'parent_id.required_unless' => 'Sélectionnez le dossier parent.',
            'parent_id.exists' => 'Ce dossier parent n\'existe pas.',
            'name.required' => 'Saisissez le nom du dossier.',
            'name.max' => 'Le nom du dossier ne peut pas dépasser 120 caractères.',
            'name.not_regex' => 'Le nom du dossier contient des caractères interdits.',
        ];
    }
}
