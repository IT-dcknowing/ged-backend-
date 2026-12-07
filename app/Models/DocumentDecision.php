<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Décision du circuit de validation (historique de la fenêtre « Examen du document »).
 * Une décision n'est jamais modifiée.
 */
#[Fillable(['company_id', 'document_id', 'user_id', 'action', 'step', 'step_label', 'reason', 'version_number', 'created_at'])]
class DocumentDecision extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const SUBMITTED = 'soumission';

    public const TAKEN = 'prise_en_charge';

    public const APPROVED = 'validation';

    public const REJECTED = 'rejet';

    /** Circuits (07/12/2026, série 2, point 4). */
    public const STEP_APPROVED = 'etape_validee';

    public const STEP_SKIPPED = 'etape_passee';

    public const CORRECTION = 'correction';

    public const LABELS = [
        self::SUBMITTED => 'Soumission',
        self::TAKEN => 'Prise en charge',
        self::STEP_APPROVED => 'Étape validée',
        self::STEP_SKIPPED => 'Étape passée',
        self::APPROVED => 'Validation',
        self::CORRECTION => 'Correction demandée',
        self::REJECTED => 'Rejet',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version_number' => 'integer', 'step' => 'integer', 'created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
