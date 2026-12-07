<?php

namespace App\Http\Resources;

use App\Models\Folder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dossier de l'arborescence (lot 2.2).
 *
 * @mixin Folder
 */
class FolderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'client_id' => $this->client_id,
            'space' => $this->space,
            'name' => $this->name,
            'code' => $this->code,
            'model_key' => $this->model_key,
            'path' => $this->path,
            'depth' => $this->depth,
            'level' => $this->level,
            'kind' => $this->kind->value,
            'kind_label' => $this->kind->label(),
            'is_restricted' => $this->is_restricted,
            'access_level' => $this->access_level,
            'is_read_only' => $this->is_read_only,
            'is_system' => $this->is_system,
            'client' => $this->whenLoaded('client', fn () => $this->client ? [
                'id' => $this->client->id,
                'code' => $this->client->code,
                'name' => $this->client->name,
            ] : null),
            'children_count' => $this->whenCounted('children'),
            'children' => FolderResource::collection($this->whenLoaded('children')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
