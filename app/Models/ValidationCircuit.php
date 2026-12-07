<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Circuit de validation réutilisable (07/12/2026, série 2, point 4) : une suite d'étapes, chacune
 * désignant qui valide. Plusieurs types documentaires peuvent suivre le même circuit.
 */
#[Fillable(['company_id', 'name', 'is_default', 'created_by'])]
class ValidationCircuit extends Model
{
    use BelongsToCompany;

    public const DEFAULT_NAME = 'Validation standard';

    public const MAX_STEPS = 5;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /**
     * @return HasMany<ValidationCircuitStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ValidationCircuitStep::class)->orderBy('position');
    }

    /**
     * @return HasMany<DocumentType, $this>
     */
    public function types(): HasMany
    {
        return $this->hasMany(DocumentType::class);
    }

    /**
     * Circuit par défaut de l'organisation (une étape : les valideurs du périmètre), créé au besoin.
     */
    public static function defaultFor(int $companyId): self
    {
        $circuit = self::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('is_default', true)->first();

        if ($circuit !== null) {
            return $circuit;
        }

        $circuit = self::query()->withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId, 'name' => self::DEFAULT_NAME],
            ['is_default' => true],
        );
        $circuit->forceFill(['is_default' => true])->save();

        if (! $circuit->steps()->exists()) {
            $circuit->steps()->create([
                'position' => 1,
                'label' => 'Validation',
                'approver_type' => ValidationCircuitStep::PERIMETER,
            ]);
        }

        return $circuit;
    }

    /**
     * Copie figée des étapes, enregistrée dans le document au moment de la soumission.
     *
     * @return list<array{label: string, type: string, role: string|null}>
     */
    public function snapshot(): array
    {
        return $this->steps->map(fn (ValidationCircuitStep $s) => [
            'label' => $s->label,
            'type' => $s->approver_type,
            'role' => $s->approver_role,
        ])->values()->all();
    }
}
