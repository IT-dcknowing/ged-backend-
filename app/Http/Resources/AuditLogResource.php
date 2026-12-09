<?php

namespace App\Http\Resources;

use App\Models\AuditLog;
use App\Support\AuditLogPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Entrée du journal d'activité : action, catégorie, auteur, objet concerné, détail (panneau).
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $category = AuditLogPresenter::category($this->event);

        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'event' => ['key' => $this->event->value, 'label' => $this->event->label()],
            'category' => ['key' => $category, 'label' => AuditLogPresenter::CATEGORIES[$category]],
            'result' => $this->result,
            'email' => $this->email,
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'actor' => $this->actor ? ['id' => $this->actor->id, 'name' => $this->actor->name] : null,
            'target' => AuditLogPresenter::target($this->resource, $request->user()),
            'company_id' => $this->company_id,
            'ip' => $this->ip,
            'user_agent' => $this->user_agent,
            'details' => AuditLogPresenter::details($this->resource, $request->user()) ?: null,
        ];
    }
}
