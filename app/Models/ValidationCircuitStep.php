<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Étape d'un circuit de validation : qui valide à ce niveau.
 */
#[Fillable(['validation_circuit_id', 'position', 'label', 'approver_type', 'approver_role'])]
class ValidationCircuitStep extends Model
{
    public $timestamps = false;

    /** Valideurs du périmètre du document (Direction, responsable du département concerné). */
    public const PERIMETER = 'perimeter';

    /** Responsable du département du document (client suivi ou dossier du service). */
    public const DEPARTMENT_MANAGER = 'department_manager';

    /** Comptes ayant un rôle donné (Directeur, Responsable de département...). */
    public const ROLE = 'role';

    /** Repli : comptes qui voient toute l'organisation et valident (Direction). */
    public const DIRECTION = 'direction';

    /**
     * Valideurs choisis par le déposant (09/12/2026) : remplace la première étape du circuit ; l'un
     * d'eux suffit. Jamais proposé dans les circuits (choix fait au dépôt).
     */
    public const DESIGNATED = 'designated';

    public const TYPES = [self::PERIMETER, self::DEPARTMENT_MANAGER, self::ROLE];

    public const TYPE_LABELS = [
        self::PERIMETER => 'Valideurs du périmètre',
        self::DEPARTMENT_MANAGER => 'Responsable du département du document',
        self::ROLE => 'Un rôle',
        self::DIRECTION => 'Direction',
        self::DESIGNATED => 'Valideurs désignés',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * @return BelongsTo<ValidationCircuit, $this>
     */
    public function circuit(): BelongsTo
    {
        return $this->belongsTo(ValidationCircuit::class, 'validation_circuit_id');
    }
}
