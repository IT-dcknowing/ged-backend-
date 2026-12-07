<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'requires_validation' => (bool) $this->requires_validation,
            // null avec une validation requise : circuit par défaut de l'organisation.
            'validation_circuit_id' => $this->requires_validation ? $this->validation_circuit_id : null,
            'is_active' => $this->is_active !== false,
            'space' => $this->space,
            'target' => $this->target,
            'cabinet_only' => (bool) $this->cabinet_only,
            'file_extensions' => $this->file_extensions,
            'description' => $this->description,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'code' => $this->category->code,
                'name' => $this->category->name,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
