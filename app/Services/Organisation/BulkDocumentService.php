<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Models\Document;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\Crypto\DocumentIntegrityException;
use App\Services\Documents\Processing\ScanResult;
use App\Services\Security\AuditLogger;
use App\Support\ChunkStream;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Actions groupées de l'Explorateur (étape 2, décisions B1 et B2 du 01/12/2026).
 *
 * Chaque document est traité comme s'il l'était seul : mêmes droits, même périmètre, mêmes règles
 * (exercice clôturé, verrou des documents validés avec motif). Un document refusé est ignoré, avec
 * son motif, sans bloquer les autres. Chaque document traité est journalisé comme une action
 * individuelle, et le lot l'est une fois en plus (résumé).
 */
class BulkDocumentService
{
    public const MAX_DOCUMENTS = 100;

    /** Plafond du ZIP : 1 Go de contenu en clair (décision B2). */
    public const ZIP_MAX_BYTES = 1024 * 1024 * 1024;

    /** Formats déjà compressés : stockés tels quels dans le ZIP (pas de recompression inutile). */
    private const STORED = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'tif', 'tiff', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'zip'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly DocumentValidationService $validation,
        private readonly DocumentStorageService $storage,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<int>  $ids
     * @return array{done: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string|null, reason: string}>}
     */
    public function trash(array $ids, User $actor, ?string $reason): array
    {
        return $this->run('trash', $ids, $actor, function (Document $document) use ($actor, $reason) {
            $this->authorize($actor, 'delete', $document, 'Droit de suppression insuffisant, ou document validé réservé au Responsable GED.');
            $this->requireReason($document, $reason);
            $this->documents->trash($document, $actor, $reason);
        });
    }

    /**
     * @param  list<int>  $ids
     * @return array{done: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string|null, reason: string}>}
     */
    public function move(array $ids, Folder $destination, User $actor, ?string $reason, bool $confirmShare = false): array
    {
        // Partage involontaire (07/12/2026) : confirmation demandée AVANT de déplacer quoi que ce soit.
        if (! $confirmShare) {
            Document::query()->visibleTo($actor)->whereIn('id', $ids)->with('folder')->get()
                ->each(fn (Document $document) => PerimeterService::ensureSharingConfirmed($document->folder, $destination, false));
        }

        return $this->run('move', $ids, $actor, function (Document $document) use ($actor, $destination, $reason, $confirmShare) {
            $this->authorize($actor, 'move', $document, 'Droit de déplacement insuffisant, ou document validé réservé au Responsable GED.');
            $this->requireReason($document, $reason);
            $this->documents->move($document, $destination, $actor, $reason, $confirmShare);
        }, ['to' => $destination->auditReference()]);
    }

    /**
     * @param  list<int>  $ids
     * @return array{done: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string|null, reason: string}>}
     */
    public function submit(array $ids, User $actor): array
    {
        return $this->run('submit', $ids, $actor, function (Document $document) use ($actor) {
            $this->authorize($actor, 'submit', $document, $document->status === Document::STATUS_DRAFT
                ? 'Seul le déposant d\'un brouillon peut le soumettre.'
                : 'Seul un brouillon peut être soumis à validation.');
            $this->validation->submit($document, $actor);
        });
    }

    /**
     * Préparation du ZIP (décision B2) : documents retenus, documents écartés avec leur motif, taille
     * totale. Refus si le lot dépasse 1 Go en clair.
     *
     * @param  list<int>  $ids
     * @return array{documents: Collection<int, Document>, skipped: list<array{id: int, name: string|null, reason: string}>, total_bytes: int}
     */
    public function zipPlan(array $ids, User $actor): array
    {
        [$found, $skipped] = $this->load($ids, $actor);
        $included = collect();

        foreach ($found as $document) {
            $version = $document->currentVersion;

            if (! Gate::forUser($actor)->allows('download', $document)) {
                $skipped[] = ['id' => $document->id, 'name' => $document->stored_name, 'reason' => 'Droit de téléchargement insuffisant.'];
            } elseif ($version === null || ! $this->storage->exists($version->storage_path)) {
                $skipped[] = ['id' => $document->id, 'name' => $document->stored_name, 'reason' => 'Fichier introuvable.'];
            } elseif ($version->scan_status === ScanResult::INFECTED) {
                $skipped[] = ['id' => $document->id, 'name' => $document->stored_name, 'reason' => 'Fichier bloqué : un virus a été détecté.'];
            } elseif (ScanResult::withheld($version->scan_status)) {
                $skipped[] = ['id' => $document->id, 'name' => $document->stored_name, 'reason' => 'Fichier en attente de vérification par l\'antivirus.'];
            } else {
                $included->push($document);
            }
        }

        $total = (int) $included->sum(fn (Document $d) => (int) $d->currentVersion->size_bytes);

        if ($total > self::ZIP_MAX_BYTES) {
            throw ValidationException::withMessages(['ids' => 'La sélection dépasse 1 Go ('.StorageQuotaService::format($total).') : téléchargez-la en plusieurs fois.']);
        }

        return ['documents' => $included, 'skipped' => $skipped, 'total_bytes' => $total];
    }

    /**
     * Écrit le ZIP dans la sortie, en flux : chaque fichier est déchiffré bloc par bloc et compressé
     * à la volée ; rien n'est écrit sur le disque. Un fichier illisible (en-tête ou premier bloc) est
     * écarté avant l'envoi et journalisé ; une altération plus loin interrompt le ZIP.
     *
     * @param  Collection<int, Document>  $documents
     */
    public function writeZip(Collection $documents, User $actor, ZipStream $zip): void
    {
        $readable = $documents->filter(function (Document $document) use ($actor) {
            $version = $document->currentVersion->setRelation('document', $document);

            try {
                $this->storage->assertReadable($version);

                return true;
            } catch (DocumentIntegrityException $e) {
                $this->documents->logIntegrityFailure($document, $version, $actor, $e->getMessage());

                return false;
            }
        });

        $names = [];

        foreach ($readable as $document) {
            $version = $document->currentVersion;
            $entry = $this->entryName($document, $names);
            $stream = new ChunkStream($this->storage->chunks($version));

            $zip->addFileFromPsr7Stream(
                fileName: $entry,
                stream: $stream,
                compressionMethod: in_array(strtolower((string) $version->extension), self::STORED, true) ? CompressionMethod::STORE : CompressionMethod::DEFLATE,
                lastModificationDateTime: $version->created_at?->toDateTimeImmutable(),
                exactSize: (int) $version->size_bytes,
            );

            $this->documents->logAccess($document, $actor, true);
        }

        $zip->finish();

        $this->audit->log(AuditEvent::DocumentsZipDownloaded, true, details: [
            'documents' => $readable->count(),
            'excluded' => $documents->count() - $readable->count(),
            'size_bytes' => (int) $readable->sum(fn (Document $d) => (int) $d->currentVersion->size_bytes),
        ], actor: $actor);
    }

    /**
     * Chemin dans le ZIP : arborescence du dossier (« CLI-0042/EX_2026/Banque/nom.pdf »,
     * « CABINET/Direction/nom.pdf »), chaque segment nettoyé ; doublon éventuel suffixé.
     *
     * @param  array<string, true>  $names
     */
    private function entryName(Document $document, array &$names): string
    {
        $segments = array_map(
            fn (string $segment) => trim((string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', Str::ascii($segment)), ' .') ?: 'dossier',
            array_filter(explode('/', (string) $document->folder?->path)),
        );
        $file = trim((string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', Str::ascii($document->stored_name)), ' .') ?: 'document';
        $base = implode('/', [...$segments, '']);
        $candidate = $base.$file;

        for ($i = 2; isset($names[mb_strtolower($candidate)]); $i++) {
            $candidate = $base.pathinfo($file, PATHINFO_FILENAME).'-'.$i.'.'.pathinfo($file, PATHINFO_EXTENSION);
        }

        $names[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: Collection<int, Document>, 1: list<array{id: int, name: string|null, reason: string}>}
     */
    private function load(array $ids, User $actor): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = Document::query()->visibleTo($actor)->whereIn('id', $ids)
            ->with(['folder', 'currentVersion', 'client'])->get()->keyBy('id');
        $skipped = [];

        foreach ($ids as $id) {
            if (! $found->has($id)) {
                $skipped[] = ['id' => $id, 'name' => null, 'reason' => 'Document introuvable, dans la corbeille ou hors de votre périmètre.'];
            }
        }

        return [$found->values(), $skipped];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $details
     * @return array{done: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string|null, reason: string}>}
     */
    private function run(string $action, array $ids, User $actor, callable $each, array $details = []): array
    {
        [$found, $skipped] = $this->load($ids, $actor);
        $done = [];

        foreach ($found as $document) {
            try {
                $each($document);
                $done[] = ['id' => $document->id, 'name' => $document->stored_name];
            } catch (ValidationException $e) {
                $skipped[] = ['id' => $document->id, 'name' => $document->stored_name, 'reason' => (string) collect($e->errors())->flatten()->first()];
            }
        }

        $this->audit->log(AuditEvent::DocumentsBulkAction, true, details: [
            'action' => $action,
            'done' => count($done),
            'skipped' => count($skipped),
            ...$details,
        ], actor: $actor);

        return ['done' => $done, 'skipped' => $skipped];
    }

    private function authorize(User $actor, string $ability, Document $document, string $message): void
    {
        if (! Gate::forUser($actor)->allows($ability, $document)) {
            throw ValidationException::withMessages(['document' => $message]);
        }
    }

    /** Document validé (décision L3) : motif de 10 caractères au moins, commun au lot. */
    private function requireReason(Document $document, ?string $reason): void
    {
        if ($document->status === Document::STATUS_APPROVED && mb_strlen(trim((string) $reason)) < 10) {
            throw ValidationException::withMessages(['reason' => 'Document validé : un motif de 10 caractères au moins est obligatoire.']);
        }
    }
}
