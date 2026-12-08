<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Models\Document;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\Crypto\DocumentIntegrityException;
use App\Services\Security\AuditLogger;
use App\Support\AccessCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Copier, couper, coller dans l'Explorateur (08/12/2026), à la manière de l'explorateur de Windows.
 *
 * Couper puis coller = déplacer : chaque élément passe par le déplacement existant (mêmes droits,
 * même motif pour un document validé). Copier puis coller = un nouveau document par document copié
 * (version courante re-chiffrée, circuit de validation), et pour un dossier ajouté, une copie de
 * ses sous-dossiers et de ses documents, dans la limite de MAX_COPIED_DOCUMENTS.
 *
 * Toujours dans le même espace : même dossier client, ou Espace Cabinet. Ce qui est refusé avant
 * de commencer (partage à confirmer, motif manquant, limite, quota) bloque tout le collage ; un
 * élément refusé ensuite est ignoré, avec son motif, sans bloquer les autres.
 */
class ClipboardService
{
    public const MAX_DOCUMENTS = 100;

    public const MAX_FOLDERS = 20;

    /** Documents copiés au plus par collage, contenu des dossiers compris. */
    public const MAX_COPIED_DOCUMENTS = 200;

    public function __construct(
        private readonly DocumentService $documents,
        private readonly FolderService $folders,
        private readonly StorageQuotaService $quota,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  'copy'|'cut'  $mode
     * @param  list<int>  $documentIds
     * @param  list<int>  $folderIds
     * @return array{done: list<array{type: string, id: int, name: string}>, skipped: list<array{type: string, id: int, name: string|null, reason: string}>}
     */
    public function paste(string $mode, array $documentIds, array $folderIds, Folder $destination, User $actor, ?string $reason = null, bool $confirmShare = false): array
    {
        if (! Gate::forUser($actor)->allows('view', $destination)) {
            throw ValidationException::withMessages(['destination_id' => 'Ce dossier ne fait pas partie de votre périmètre.']);
        }

        $documentIds = array_values(array_unique(array_map('intval', $documentIds)));
        $folderIds = array_values(array_unique(array_map('intval', $folderIds)));
        $skipped = [];

        $documents = Document::query()->visibleTo($actor)->whereIn('id', $documentIds)
            ->with(['folder', 'currentVersion', 'type'])->get()->keyBy('id');
        $folders = Folder::query()->visibleTo($actor)->whereIn('id', $folderIds)->get()->keyBy('id');

        foreach ($documentIds as $id) {
            if (! $documents->has($id)) {
                $skipped[] = ['type' => 'document', 'id' => $id, 'name' => null, 'reason' => 'Document introuvable, dans la corbeille ou hors de votre périmètre.'];
            }
        }

        foreach ($folderIds as $id) {
            if (! $folders->has($id)) {
                $skipped[] = ['type' => 'folder', 'id' => $id, 'name' => null, 'reason' => 'Dossier introuvable ou hors de votre périmètre.'];
            }
        }

        $result = $mode === 'cut'
            ? $this->cut($documents->values(), $folders->values(), $destination, $actor, $reason, $confirmShare)
            : $this->copy($documents->values(), $folders->values(), $destination, $actor, $confirmShare);

        $result['skipped'] = [...$skipped, ...$result['skipped']];

        $this->audit->log(AuditEvent::DocumentsBulkAction, true, details: [
            'action' => $mode === 'cut' ? 'paste_cut' : 'paste_copy',
            'done' => count($result['done']),
            'skipped' => count($result['skipped']),
            'to' => $destination->auditReference(),
        ], actor: $actor);

        return $result;
    }

    /**
     * Couper puis coller : déplacement de chaque élément.
     *
     * @param  Collection<int, Document>  $documents
     * @param  Collection<int, Folder>  $folders
     * @return array{done: list<array{type: string, id: int, name: string}>, skipped: list<array{type: string, id: int, name: string|null, reason: string}>}
     */
    private function cut(Collection $documents, Collection $folders, Folder $destination, User $actor, ?string $reason, bool $confirmShare): array
    {
        // Partage involontaire (07/12/2026) : confirmation demandée AVANT de déplacer quoi que ce soit.
        if (! $confirmShare) {
            $documents->each(fn (Document $document) => PerimeterService::ensureSharingConfirmed($document->folder, $destination, false));
            $folders->each(fn (Folder $folder) => PerimeterService::ensureSharingConfirmed($folder, $destination, false));
        }

        // Document validé (décision L3) : motif commun demandé avant de commencer.
        $locked = $documents->contains(fn (Document $document) => $document->status === Document::STATUS_APPROVED
            && $document->folder_id !== $destination->id && Gate::forUser($actor)->allows('move', $document));

        if ($locked && mb_strlen(trim((string) $reason)) < 10) {
            throw ValidationException::withMessages(['reason' => 'Document validé : un motif de 10 caractères au moins est obligatoire pour le déplacer.']);
        }

        $done = [];
        $skipped = [];

        foreach ($folders as $folder) {
            $this->attempt('folder', $folder->id, $folder->name, $done, $skipped, function () use ($folder, $destination, $actor, $confirmShare) {
                if (! Gate::forUser($actor)->allows('manage', $folder)) {
                    throw ValidationException::withMessages(['folder' => 'Droit insuffisant pour déplacer ce dossier.']);
                }

                return $this->folders->move($folder, $destination, $actor, $confirmShare)->name;
            });
        }

        foreach ($documents as $document) {
            $this->attempt('document', $document->id, $document->stored_name, $done, $skipped, function () use ($document, $destination, $actor, $reason, $confirmShare) {
                if (! Gate::forUser($actor)->allows('move', $document)) {
                    throw ValidationException::withMessages(['document' => 'Droit de déplacement insuffisant, ou document validé réservé au Responsable GED.']);
                }

                return $this->documents->move($document->fresh(['folder']) ?? $document, $destination, $actor, $reason, $confirmShare)->stored_name;
            });
        }

        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Copier puis coller : nouveaux documents, et copie des dossiers avec leur contenu.
     *
     * @param  Collection<int, Document>  $documents
     * @param  Collection<int, Folder>  $folders
     * @return array{done: list<array{type: string, id: int, name: string}>, skipped: list<array{type: string, id: int, name: string|null, reason: string}>}
     */
    private function copy(Collection $documents, Collection $folders, Folder $destination, User $actor, bool $confirmShare): array
    {
        $accessible = AccessCache::accessibleFolderIds($actor);

        // Contenu de chaque dossier copié : sous-dossiers accessibles et leurs documents.
        $contents = $folders->mapWithKeys(function (Folder $folder) use ($accessible) {
            $subtree = Folder::query()->where('client_id', $folder->client_id)->where('space', $folder->space)
                ->withinPath($folder->path)->get()
                ->filter(fn (Folder $f) => isset($accessible[(int) $f->id]));
            $docs = Document::query()->whereIn('folder_id', $subtree->pluck('id'))
                ->with(['folder', 'currentVersion', 'type'])->orderBy('id')->get();

            return [$folder->id => ['folders' => $subtree, 'documents' => $docs]];
        });

        $all = $documents->concat($contents->flatMap(fn (array $content) => $content['documents']));

        if ($all->count() > self::MAX_COPIED_DOCUMENTS) {
            throw ValidationException::withMessages(['items' => 'Copie trop volumineuse : '.$all->count().' documents, '.self::MAX_COPIED_DOCUMENTS.' au plus par collage. Copiez en plusieurs fois.']);
        }

        // Partage involontaire : vérifié pour chaque document copié et chaque dossier, avant tout.
        if (! $confirmShare) {
            $all->each(fn (Document $document) => PerimeterService::ensureSharingConfirmed($document->folder, $destination, false));
            $folders->each(fn (Folder $folder) => PerimeterService::ensureSharingConfirmed($folder, $destination, false));
        }

        // Quota de stockage (décision B4) : tout le lot doit tenir.
        $bytes = (int) $all->sum(fn (Document $document) => (int) $document->currentVersion?->size_bytes);
        $usedBefore = $this->quota->ensureRoom((int) $destination->company_id, $bytes, 'items');

        $done = [];
        $skipped = [];

        foreach ($folders as $folder) {
            $content = $contents[$folder->id];
            $map = null;

            $this->attempt('folder', $folder->id, $folder->name, $done, $skipped, function () use ($folder, $destination, $actor, $content, $accessible, &$map) {
                if (! Gate::forUser($actor)->allows('manage', $folder) || ! Gate::forUser($actor)->allows('create', [Folder::class, $destination])) {
                    throw ValidationException::withMessages(['folder' => 'Droit insuffisant pour copier ce dossier ici.']);
                }

                if ($content['documents']->isNotEmpty() && ! Gate::forUser($actor)->allows('create', Document::class)) {
                    throw ValidationException::withMessages(['folder' => 'Droit de dépôt insuffisant pour copier les documents de ce dossier.']);
                }

                $map = $this->folders->copy($folder, $destination, $actor, $accessible);

                return $map[$folder->id]->name;
            });

            if ($map === null) {
                continue;
            }

            foreach ($content['documents'] as $document) {
                $target = $map[$document->folder_id] ?? null;

                if ($target === null) {
                    continue;
                }

                $this->attempt('document', $document->id, $document->stored_name, $done, $skipped, function () use ($document, $target, $actor) {
                    // Partage déjà confirmé (ou sans objet) pour tout le lot, ci-dessus.
                    return $this->documents->copy($document, $target, $actor, true)->stored_name;
                }, inDone: false);
            }
        }

        foreach ($documents as $document) {
            $this->attempt('document', $document->id, $document->stored_name, $done, $skipped, function () use ($document, $destination, $actor) {
                if (! Gate::forUser($actor)->allows('copy', $document)) {
                    throw ValidationException::withMessages(['document' => 'Droit insuffisant pour copier ce document (dépôt de documents).']);
                }

                return $this->documents->copy($document, $destination, $actor, true)->stored_name;
            });
        }

        $this->quota->afterGrowth((int) $destination->company_id, $usedBefore, $actor);

        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Exécute une action sur un élément ; un refus métier (ou un fichier altéré) l'ignore, avec son motif.
     * Le contenu d'un dossier copié n'apparaît dans le bilan que s'il est refusé.
     *
     * @param  list<array{type: string, id: int, name: string}>  $done
     * @param  list<array{type: string, id: int, name: string|null, reason: string}>  $skipped
     */
    private function attempt(string $type, int $id, string $name, array &$done, array &$skipped, callable $action, bool $inDone = true): void
    {
        try {
            $result = $action();

            if ($inDone) {
                $done[] = ['type' => $type, 'id' => $id, 'name' => (string) $result];
            }
        } catch (ValidationException $e) {
            $skipped[] = ['type' => $type, 'id' => $id, 'name' => $name, 'reason' => (string) collect($e->errors())->flatten()->first()];
        } catch (DocumentIntegrityException) {
            $skipped[] = ['type' => $type, 'id' => $id, 'name' => $name, 'reason' => 'Fichier altéré ou illisible : il ne peut pas être copié.'];
        }
    }
}
