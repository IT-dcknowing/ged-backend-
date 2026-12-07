<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Partage nominatif d'un document (série 2, point 6.1) : consultation seule, pour un collaborateur
 * de l'organisation. Ne donne aucun droit de modification ni de validation.
 */
#[Fillable(['company_id', 'document_id', 'user_id', 'shared_by', 'created_at'])]
class DocumentShare extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const MAX_RECIPIENTS = 20;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sharer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }
}
