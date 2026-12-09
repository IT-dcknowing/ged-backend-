<?php

namespace App\Http\Resources;

use App\Models\Document;
use App\Models\ValidationCircuitStep;
use App\Services\Documents\Processing\ScanResult;
use App\Services\Organisation\DocumentStorageService;
use App\Services\Organisation\DocumentValidationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fiche d'un document pour l'Explorateur (lot 3.2).
 *
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $version = $this->currentVersion;
        $user = $request->user();

        return [
            'id' => $this->id,
            'name' => $this->stored_name,
            'label' => $this->label,
            'tiers' => $this->tiers,
            'amount' => $this->amount,
            'document_date' => $this->document_date?->toDateString(),
            'status' => $this->status,
            'status_label' => Document::STATUS_LABELS[$this->status] ?? $this->status,
            'validation' => $this->inWorkflow() ? [
                'validator' => $this->validator?->name,
                'submitted_at' => $this->submitted_at?->toIso8601String(),
                'decided_at' => $this->decided_at?->toIso8601String(),
                'reject_reason' => $this->reject_reason,
                'own_deposit' => $user ? DocumentValidationService::isOwnDeposit($this->resource, $user) : false,
                // Circuit (07/12/2026, série 2, point 4) : étape en cours et étapes copiées à la soumission.
                'step' => $this->validation_step,
                'steps' => array_map(fn (array $s) => $s['label'], $this->validation_steps ?? []),
                'step_label' => $this->validation_step !== null ? ($this->validation_steps[$this->validation_step - 1]['label'] ?? null) : null,
                'step_fallback' => $this->validation_step_type === ValidationCircuitStep::DIRECTION,
            ] : null,
            'space' => $this->space,
            'folder_id' => $this->folder_id,
            'client' => $this->client ? array_filter([
                'id' => $this->client->id,
                'code' => $this->client->code,
                'name' => $this->client->name,
                'departments' => $this->client->relationLoaded('departments') ? $this->client->departments->pluck('name')->all() : null,
            ], fn ($v) => $v !== null) : null,
            'type' => $this->type ? ['id' => $this->type->id, 'code' => $this->type->code, 'name' => $this->type->name] : null,
            'depositor' => $this->depositor?->name,
            'deposited_at' => $this->created_at?->toIso8601String(),
            'versions_count' => $this->versions_count,
            'file' => $version ? [
                'extension' => $version->extension,
                'mime_type' => $version->mime_type,
                'size_bytes' => $version->size_bytes,
                'original_name' => $version->original_name,
                'scan_status' => $version->scan_status,
                // Étape 3 (T2) : un fichier Office converti en PDF s'affiche dans la visionneuse ;
                // un fichier infecté jamais, ni un fichier pas encore analysé si l'antivirus est obligatoire.
                'previewable' => ! ScanResult::withheld($version->scan_status)
                    && (DocumentStorageService::previewable($version->mime_type, $version->extension) || $version->preview_status === 'disponible'),
                'preview_converted' => ! DocumentStorageService::previewable($version->mime_type, $version->extension) && $version->preview_status === 'disponible',
                'text_status' => $version->text_status,
            ] : null,
            // Étape 3 (T4) : valeurs détectées dans le texte, différentes de la fiche, à accepter ou non.
            'suggestions' => $version ? $this->suggestions($version->suggested_fields ?? []) : null,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'deleted_by' => $this->deleted_at ? $this->deleter?->name : null,
            'can' => [
                'download' => $user ? $user->can('download', $this->resource) && ! $this->deleted_at : false,
                'move' => $user ? $user->can('move', $this->resource) && ! $this->deleted_at : false,
                // Copier-coller (08/12/2026) : la copie est un nouveau dépôt.
                'copy' => $user ? $user->can('copy', $this->resource) && ! $this->deleted_at : false,
                'edit' => $user ? ! $this->deleted_at && ! $this->folder?->is_read_only && $user->can('updateMetadata', $this->resource) : false,
                // Document validé : déplacement et corbeille demandent un motif (L3).
                'reason_required' => $this->status === Document::STATUS_APPROVED,
                'add_version' => $user ? $user->can('addVersion', $this->resource) && ! $this->deleted_at : false,
                'delete' => $user ? $user->can('delete', $this->resource) && ! $this->deleted_at : false,
                'restore' => $user ? $user->can('restore', $this->resource) && (bool) $this->deleted_at : false,
                'submit' => $user ? ! $this->deleted_at && $user->can('submit', $this->resource) : false,
                'validate' => $user ? ! $this->deleted_at && $user->can('validate', $this->resource) : false,
                // Partage nominatif (série 2, point 6.1) : consultation seule, jamais repartagé par un destinataire.
                'share' => $user ? ! $this->deleted_at && $user->can('share', $this->resource) : false,
            ],
        ];
    }

    /**
     * Valeurs proposées qui diffèrent de la fiche (une valeur déjà identique n'est pas reproposée).
     *
     * @param  array<string, mixed>  $fields
     * @return array{document_date?: string, tiers?: string, amount?: int}|null
     */
    private function suggestions(array $fields): ?array
    {
        $current = [
            'document_date' => $this->document_date?->toDateString(),
            'tiers' => $this->tiers,
            'amount' => $this->amount,
        ];
        $different = array_filter(
            array_intersect_key($fields, $current),
            fn ($value, $key) => $value !== null && (string) $value !== (string) ($current[$key] ?? ''),
            ARRAY_FILTER_USE_BOTH,
        );

        return $different ?: null;
    }
}
