<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Type documentaire (lot 3.1, CDC section 9, Q-07).
 *
 * Exemples : DECL (déclarations), FACT (factures), BIL (bilans), …
 * Un type appartient à une catégorie et peut être soumis à validation.
 */
#[Fillable(['company_id', 'document_category_id', 'space', 'code', 'name', 'target', 'cabinet_only', 'position', 'requires_validation', 'validation_circuit_id', 'is_active', 'file_extensions', 'description'])]
class DocumentType extends Model
{
    use BelongsToCompany;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['requires_validation' => 'boolean', 'is_active' => 'boolean', 'cabinet_only' => 'boolean', 'position' => 'integer'];
    }

    /**
     * Dossier de rangement : la clé du modèle, avec l'exercice pour les rubriques d'un exercice.
     */
    public function targetsExercise(): bool
    {
        return str_starts_with((string) $this->target, 'ex/');
    }

    /**
     * @return BelongsTo<ValidationCircuit, $this>
     */
    public function circuit(): BelongsTo
    {
        return $this->belongsTo(ValidationCircuit::class, 'validation_circuit_id');
    }

    /**
     * Circuit suivi par les documents du type (07/12/2026, série 2, point 4) : le sien, sinon le
     * circuit par défaut de l'organisation ; aucun si le type ne demande pas de validation.
     */
    public function effectiveCircuit(): ?ValidationCircuit
    {
        if (! $this->requires_validation) {
            return null;
        }

        return ($this->validation_circuit_id !== null
            ? ValidationCircuit::query()->withoutGlobalScopes()->where('company_id', $this->company_id)->find($this->validation_circuit_id)
            : null) ?? ValidationCircuit::defaultFor((int) $this->company_id);
    }

    /**
     * @return BelongsTo<DocumentCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id');
    }

    /**
     * @return array{id: int, code: string, name: string, requires_validation: bool}
     */
    public function auditReference(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'requires_validation' => (bool) $this->requires_validation,
        ];
    }

    /**
     * Retourne la liste des extensions autorisées sous forme de tableau.
     *
     * @return array<string>
     */
    public function allowedExtensions(): array
    {
        if (! $this->file_extensions) {
            return [];
        }

        return array_map('trim', explode(',', $this->file_extensions));
    }
}
