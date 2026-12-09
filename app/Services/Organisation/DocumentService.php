<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Jobs\ProcessDocumentVersion;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\Crypto\DocumentCipher;
use App\Services\Documents\Crypto\DocumentIntegrityException;
use App\Services\Documents\Processing\ScanResult;
use App\Services\Documents\Processing\VirusScanner;
use App\Services\Security\AuditLogger;
use App\Support\DocumentTree;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Dépôt guidé et classement des documents (lot 3.2, maquette du module documents, X3, X4).
 *
 * Le type de document détermine le dossier de rangement : pour un client, la rubrique du
 * modèle (dans l'exercice choisi si besoin), éventuellement un de ses sous-dossiers ; pour
 * l'Espace Cabinet, la rubrique proposée par le type ou un autre dossier choisi.
 */
class DocumentService
{
    public function __construct(
        private readonly DocumentStorageService $storage,
        private readonly DocumentNamingService $naming,
        private readonly AuditLogger $audit,
        private readonly DocumentValidationService $validation,
        private readonly CompanySettingsService $settings,
        private readonly NotificationService $notifications,
        private readonly DocumentCipher $cipher,
        private readonly StorageQuotaService $quota,
        private readonly VirusScanner $scanner,
    ) {}

    /**
     * Dossier de rangement d'un dépôt.
     *
     * @param  array{space: string, client_id?: int|null, document_type_id: int, exercise?: int|null, folder_id?: int|null}  $data
     */
    public function resolveTarget(array $data, User $actor): Folder
    {
        // Espace des clients : réservé aux cabinets (02/12/2026).
        if (($data['space'] ?? null) === 'client' && ! $actor->hasOrganizationModule('clients')) {
            throw ValidationException::withMessages(['space' => 'Une entreprise dépose ses documents dans l\'Espace Entreprise.']);
        }

        $type = DocumentType::query()->findOrFail($data['document_type_id']);

        if (! $type->is_active) {
            throw ValidationException::withMessages(['document_type_id' => 'Ce type de document est désactivé.']);
        }

        if ($type->space !== $data['space']) {
            throw ValidationException::withMessages(['document_type_id' => 'Ce type ne correspond pas à l\'espace choisi.']);
        }

        if ($data['space'] === 'cabinet') {
            $folder = Folder::query()->where('space', 'cabinet')->find($data['folder_id'] ?? null)
                ?? Folder::query()->where('space', 'cabinet')->where('model_key', $type->target)->whereNull('parent_id')->first();
        } else {
            $client = Client::query()->visibleTo($actor)->find($data['client_id'] ?? null);

            if ($client === null) {
                throw ValidationException::withMessages(['client_id' => 'Choisissez un client de votre périmètre.']);
            }

            $base = $this->modelFolder($client, (string) $type->target, $data['exercise'] ?? null);
            $folder = $base;

            if (! empty($data['folder_id']) && (int) $data['folder_id'] !== $base->id) {
                $folder = Folder::query()->where('client_id', $client->id)->withinPath($base->path)->find($data['folder_id']);

                if ($folder === null) {
                    throw ValidationException::withMessages(['folder_id' => 'Le sous-dossier doit appartenir à la rubrique du type choisi.']);
                }
            }
        }

        if ($folder === null) {
            throw ValidationException::withMessages(['folder_id' => 'Choisissez le dossier de rangement.']);
        }

        $this->ensureWritable($folder, $actor);

        return $folder;
    }

    /**
     * Dépose un ou plusieurs fichiers dans un dossier.
     *
     * @param  list<UploadedFile>  $files
     * @param  array{document_type_id: int, document_date: string, tiers?: string|null, label?: string|null, amount?: int|null}  $data
     * @return list<Document>
     */
    public function deposit(Folder $folder, array $files, array $data, User $actor): array
    {
        $type = DocumentType::query()->findOrFail($data['document_type_id']);
        $owner = $folder->isCabinet() ? DocumentNamingService::internalOwner((int) $folder->company_id) : (string) $folder->client?->code;

        // Dépôt multiple désactivé dans les Paramètres (S3) : un fichier à la fois.
        if (count($files) > 1 && ! $this->settings->get('deposit.multiple', (int) $folder->company_id)) {
            throw ValidationException::withMessages(['files' => 'Le dépôt multiple est désactivé : déposez un fichier à la fois.']);
        }
        $maxBytes = $this->settings->maxBytes((int) $folder->company_id);

        // Valideurs choisis par le déposant (09/12/2026) : contrôlés avant tout enregistrement.
        $designated = $type->requires_validation
            ? $this->validation->checkDesignated($folder, $actor, $data['validators'] ?? [])
            : [];

        // Tous les fichiers sont contrôlés avant d'en enregistrer un seul.
        $scans = [];

        foreach ($files as $file) {
            $this->storage->check($file, $maxBytes, (int) $folder->company_id);
            $this->ensureNotDuplicate($folder, (string) $file->getRealPath());
        }

        // Antivirus au dépôt, en flux (décision T1) : un fichier infecté bloque tout le dépôt.
        foreach ($files as $file) {
            $scans[spl_object_id($file)] = $this->scanUpload($file, $folder, $actor, 'files');
        }

        // Quota de stockage de la compagnie (décision B4) : le lot entier doit tenir.
        $usedBefore = $this->quota->ensureRoom((int) $folder->company_id, (int) collect($files)->sum(fn (UploadedFile $f) => (int) $f->getSize()), 'files');

        $documents = [];

        foreach ($files as $file) {
            $label = count($files) === 1 && filled($data['label'] ?? null)
                ? (string) $data['label']
                : pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $stored = $this->storage->store($file, (int) $folder->company_id);
            $stored['scan_status'] = $scans[spl_object_id($file)] ?? ScanResult::NOT_SCANNED;

            try {
                $documents[] = DB::transaction(function () use ($folder, $type, $data, $label, $stored, $owner, $actor, $designated) {
                    $name = $this->uniqueName($folder, $this->naming->name(
                        $data['document_date'], $owner, $type->code, $data['tiers'] ?? null, $label, $stored['extension'],
                    ));

                    $document = Document::create([
                        'company_id' => $folder->company_id,
                        'space' => $folder->space,
                        'client_id' => $folder->client_id,
                        'folder_id' => $folder->id,
                        'document_type_id' => $type->id,
                        'stored_name' => $name,
                        'label' => mb_substr($label, 0, 160),
                        'tiers' => filled($data['tiers'] ?? null) ? mb_substr((string) $data['tiers'], 0, 120) : null,
                        'amount' => $data['amount'] ?? null,
                        'document_date' => $data['document_date'],
                        // Validation selon le type (X3) : soumis par défaut, ou gardé en brouillon.
                        'status' => $status = DocumentValidationService::initialStatus($type, (bool) ($data['submit'] ?? true)),
                        'submitted_at' => $status === Document::STATUS_PENDING ? now() : null,
                        'versions_count' => 1,
                        'depositor_id' => $actor->id,
                        'designated_validators' => $designated !== [] ? $designated : null,
                    ]);

                    $version = DocumentVersion::create($stored + [
                        'document_id' => $document->id,
                        'version_number' => 1,
                        'stored_name' => $name,
                        'scan_status' => 'non_analyse',
                        'uploader_id' => $actor->id,
                        'created_at' => now(),
                    ]);

                    $document->forceFill(['current_version_id' => $version->id])->save();
                    // Étape 3 : antivirus différé, texte, index, aperçu Office (après validation de la transaction).
                    ProcessDocumentVersion::dispatch($version->id);

                    // Circuit du type (07/12/2026, série 2, point 4) : copie des étapes, étape 1.
                    if ($status === Document::STATUS_PENDING) {
                        $this->validation->enterCircuit($document, $actor);
                    }

                    $this->audit->log(AuditEvent::DocumentDeposited, true, details: [
                        'document' => $document->auditReference(),
                        'folder' => $folder->auditReference(),
                        'type' => $type->code,
                        'size_bytes' => $stored['size_bytes'],
                        'status' => Document::STATUS_LABELS[$status],
                    ] + ($designated !== [] ? ['validators' => $designated] : []), actor: $actor);

                    return $document;
                });
            } catch (\Throwable $e) {
                Storage::disk(DocumentStorageService::DISK)->delete($stored['storage_path']);

                throw $e;
            }
        }

        foreach ($documents as $document) {
            $this->validation->notifyCurrentStep($document, $actor);
        }

        $this->quota->afterGrowth((int) $folder->company_id, $usedBefore, $actor);

        return $documents;
    }

    /**
     * Nouvelle version depuis la fiche (lot 3.3, RG-09) : la version précédente est conservée et
     * reste téléchargeable ; la fiche (type, date, tiers, libellé) ne change pas (INC-07). Le nom
     * garde sa base et prend l'extension du nouveau fichier si le format change.
     */
    public function addVersion(Document $document, UploadedFile $file, string $note, User $actor): Document
    {
        $folder = $document->folder;

        if ($folder->is_read_only) {
            throw ValidationException::withMessages(['file' => 'Le document est dans un exercice clôturé : aucune nouvelle version n\'est possible.']);
        }

        if (! PerimeterService::canWrite($actor, $folder)) {
            throw ValidationException::withMessages(['file' => 'Votre accès à ce dossier est en consultation seule : aucune nouvelle version n\'est possible.']);
        }

        $source = (string) $file->getRealPath();

        try {
            $this->storage->check($file, $this->settings->maxBytes((int) $document->company_id), (int) $document->company_id);
        } catch (ValidationException $e) {
            // Les contrôles du dépôt parlent de « files » : ici, le champ s'appelle « file ».
            throw ValidationException::withMessages(['file' => collect($e->errors())->flatten()->first()]);
        }

        $current = $document->currentVersion;
        $identical = $current?->content_hmac !== null
            ? hash_equals((string) $current->content_hmac, $this->cipher->contentHmac($source, (int) $document->company_id))
            : $current?->sha256 !== null && hash_equals((string) $current->sha256, (string) hash_file('sha256', $source));

        if ($identical) {
            throw ValidationException::withMessages(['file' => 'Ce fichier est identique à la version courante.']);
        }

        try {
            $this->ensureNotDuplicate($folder, $source);
        } catch (ValidationException $e) {
            // Les contrôles du dépôt parlent de « files » : ici, le champ s'appelle « file ».
            throw ValidationException::withMessages(['file' => collect($e->errors())->flatten()->first()]);
        }

        $usedBefore = $this->quota->ensureRoom((int) $document->company_id, (int) $file->getSize(), 'file');
        $scan = $this->scanUpload($file, $folder, $actor, 'file');
        $stored = $this->storage->store($file, (int) $document->company_id);
        $stored['scan_status'] = $scan;

        $document = $this->recordVersion($document, $folder, $stored, mb_substr(trim($note), 0, 500), $actor, AuditEvent::DocumentVersionAdded);
        $this->quota->afterGrowth((int) $document->company_id, $usedBefore, $actor);

        return $document;
    }

    /**
     * Restauration d'une ancienne version (étape 2, décision B3) : la version k est copiée,
     * re-chiffrée, en nouvelle version n+1 ; l'historique reste intact. Mêmes contrôles qu'une
     * nouvelle version (exercice clôturé, accès en consultation, quota) ; un document du circuit
     * repasse En attente (V8).
     */
    public function restoreVersion(Document $document, DocumentVersion $version, ?string $comment, User $actor): Document
    {
        $folder = $document->folder;

        if ($folder->is_read_only) {
            throw ValidationException::withMessages(['version' => 'Le document est dans un exercice clôturé : aucune restauration n\'est possible.']);
        }

        if (! PerimeterService::canWrite($actor, $folder)) {
            throw ValidationException::withMessages(['version' => 'Votre accès à ce dossier est en consultation seule : aucune restauration n\'est possible.']);
        }

        $current = $document->currentVersion;

        if ($version->id === $current?->id) {
            throw ValidationException::withMessages(['version' => 'Cette version est déjà la version courante.']);
        }

        if ($current?->content_hmac !== null && $version->content_hmac !== null && hash_equals($current->content_hmac, $version->content_hmac)) {
            throw ValidationException::withMessages(['version' => 'Le contenu de cette version est identique à la version courante.']);
        }

        if ($version->scan_status === ScanResult::INFECTED) {
            throw ValidationException::withMessages(['version' => 'Cette version contient un virus : elle ne peut pas être restaurée.']);
        }

        $usedBefore = $this->quota->ensureRoom((int) $document->company_id, (int) $version->size_bytes, 'version');
        $stored = $this->storage->storeCopy($version->setRelation('document', $document), (int) $document->company_id);
        $stored['scan_status'] = $version->scan_status;

        $note = 'Restauration de la version '.$version->version_number.(filled($comment) ? ' : '.trim((string) $comment) : '');
        $document = $this->recordVersion($document, $folder, $stored, mb_substr($note, 0, 500), $actor, AuditEvent::DocumentVersionRestored, $version->version_number);
        $this->quota->afterGrowth((int) $document->company_id, $usedBefore, $actor);

        return $document;
    }

    /**
     * Enregistre une version déjà chiffrée sur le disque (nouvelle version ou restauration).
     *
     * @param  array<string, mixed>  $stored
     */
    private function recordVersion(Document $document, Folder $folder, array $stored, string $note, User $actor, AuditEvent $event, ?int $restoredFrom = null): Document
    {
        try {
            return DB::transaction(function () use ($document, $folder, $note, $stored, $actor, $event, $restoredFrom) {
                // Verrou : deux envois simultanés ne prennent pas le même numéro de version.
                $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
                $number = (int) DocumentVersion::query()->where('document_id', $locked->id)->max('version_number') + 1;

                $name = $locked->stored_name;
                $extension = $stored['extension'];

                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $extension) {
                    $name = $this->uniqueName($folder, pathinfo($name, PATHINFO_FILENAME).'.'.$extension, $locked->id);
                }

                $version = DocumentVersion::create($stored + [
                    'document_id' => $locked->id,
                    'version_number' => $number,
                    'stored_name' => $name,
                    'scan_status' => 'non_analyse',
                    'note' => mb_substr(trim($note), 0, 500),
                    'uploader_id' => $actor->id,
                    'created_at' => now(),
                ]);

                $locked->forceFill([
                    'current_version_id' => $version->id,
                    'versions_count' => $number,
                    'stored_name' => $name,
                ])->save();
                ProcessDocumentVersion::dispatch($version->id);

                // Document du circuit (rejeté, validé...) : la nouvelle version repasse En attente.
                $this->validation->resubmitAfterNewVersion($locked, $actor);

                $this->audit->log($event, true, details: array_filter([
                    'document' => $locked->auditReference(),
                    'version' => $number,
                    'restored_from' => $restoredFrom,
                    'note' => $version->note,
                    'size_bytes' => $stored['size_bytes'],
                ], fn ($value) => $value !== null), actor: $actor);

                return $locked;
            });
        } catch (\Throwable $e) {
            Storage::disk(DocumentStorageService::DISK)->delete($stored['storage_path']);

            throw $e;
        }
    }

    public function move(Document $document, Folder $destination, User $actor, ?string $reason = null, bool $confirmShare = false): Document
    {
        $source = $document->folder;

        // Le dossier d'origine doit aussi être accessible en écriture (un accès en consultation ne
        // permet pas de sortir un document de son dossier).
        if (! PerimeterService::canWrite($actor, $source)) {
            throw ValidationException::withMessages(['document' => "Votre accès au dossier d'origine est en consultation seule : le document ne peut pas en être déplacé."]);
        }

        if ($destination->space !== $source->space || $destination->client_id !== $source->client_id) {
            throw ValidationException::withMessages(['destination_id' => 'Le document reste dans le même dossier client ou dans l\'Espace Cabinet.']);
        }

        if ($destination->id === $source->id) {
            throw ValidationException::withMessages(['destination_id' => 'Le document est déjà dans ce dossier.']);
        }

        if ($source->is_read_only) {
            throw ValidationException::withMessages(['destination_id' => 'Le document est dans un exercice clôturé.']);
        }

        $this->ensureWritable($destination, $actor);
        // Partage involontaire (07/12/2026) : vers « Partagés avec tous » ou une rubrique ouverte,
        // depuis un dossier confidentiel, seulement après confirmation.
        PerimeterService::ensureSharingConfirmed($source, $destination, $confirmShare);
        $shared = PerimeterService::widensAudience($source, $destination);

        // Règle X4 : un nom déjà présent dans le dossier de destination prend le suffixe « -2 ».
        $previousName = $document->stored_name;
        $name = $this->uniqueName($destination, $previousName, $document->id);
        $document->forceFill(['folder_id' => $destination->id, 'stored_name' => $name])->save();

        $this->audit->log(AuditEvent::DocumentMoved, true, details: array_filter([
            'document' => $document->auditReference(),
            'from' => $source->auditReference(),
            'to' => $destination->auditReference(),
            'renamed_from' => $name !== $previousName ? $previousName : null,
            'reason' => filled($reason) ? mb_substr((string) $reason, 0, 300) : null,
            'shared_with_all' => $shared ? true : null,
        ], fn ($value) => $value !== null), actor: $actor);

        return $document->fresh();
    }

    /**
     * Copie d'un document (copier-coller, 08/12/2026) : un nouveau document, avec la seule version
     * courante, re-chiffrée sous une nouvelle clé, et la même fiche (type, date, tiers, libellé,
     * montant). Mêmes règles qu'un dépôt dans le dossier de destination : périmètre, écriture,
     * exercice clôturé, doublon, circuit de validation (la copie d'un document validé repasse par
     * le circuit). Les partages et l'historique ne sont pas copiés. Même espace uniquement.
     *
     * Le quota de stockage est vérifié par l'appelant, une fois pour tout le lot.
     */
    public function copy(Document $document, Folder $destination, User $actor, bool $confirmShare = false): Document
    {
        $source = $document->folder;
        $version = $document->currentVersion;
        $type = $document->type;

        if ($destination->space !== $source->space || $destination->client_id !== $source->client_id) {
            throw ValidationException::withMessages(['destination_id' => 'La copie reste dans le même dossier client ou dans l\'Espace Cabinet.']);
        }

        $this->ensureWritable($destination, $actor);

        if ($version === null || ! $this->storage->exists($version->storage_path)) {
            throw ValidationException::withMessages(['document' => 'Fichier introuvable : le document ne peut pas être copié.']);
        }

        if ($version->scan_status === ScanResult::INFECTED) {
            throw ValidationException::withMessages(['document' => 'Ce document contient un virus : il ne peut pas être copié.']);
        }

        if ($type === null || ! $type->is_active) {
            throw ValidationException::withMessages(['document' => 'Le type de ce document est désactivé : il ne peut pas être copié.']);
        }

        $duplicate = DocumentVersion::query()
            ->where(fn ($q) => $version->content_hmac !== null
                ? $q->where('content_hmac', $version->content_hmac)
                : $q->where('sha256', (string) $version->sha256))
            ->whereHas('document', fn ($q) => $q->where('folder_id', $destination->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['document' => 'Ce document est déjà présent dans le dossier de destination.']);
        }

        PerimeterService::ensureSharingConfirmed($source, $destination, $confirmShare);
        $shared = PerimeterService::widensAudience($source, $destination);

        try {
            $stored = $this->storage->storeCopy($version->setRelation('document', $document), (int) $document->company_id);
        } catch (DocumentIntegrityException $e) {
            $this->logIntegrityFailure($document, $version, $actor, $e->getMessage());

            throw $e;
        }
        $stored['scan_status'] = $version->scan_status;

        try {
            $copy = DB::transaction(function () use ($document, $destination, $type, $stored, $actor, $source, $shared) {
                $name = $this->uniqueName($destination, $document->stored_name);

                $copy = Document::create([
                    'company_id' => $destination->company_id,
                    'space' => $destination->space,
                    'client_id' => $destination->client_id,
                    'folder_id' => $destination->id,
                    'document_type_id' => $type->id,
                    'stored_name' => $name,
                    'label' => $document->label,
                    'tiers' => $document->tiers,
                    'amount' => $document->amount,
                    'document_date' => $document->document_date,
                    // Nouveau dépôt : le circuit du type s'applique, quel que soit le statut de l'original.
                    'status' => $status = DocumentValidationService::initialStatus($type, true),
                    'submitted_at' => $status === Document::STATUS_PENDING ? now() : null,
                    'versions_count' => 1,
                    'depositor_id' => $actor->id,
                ]);

                $copyVersion = DocumentVersion::create($stored + [
                    'document_id' => $copy->id,
                    'version_number' => 1,
                    'stored_name' => $name,
                    'note' => mb_substr('Copie de '.$document->stored_name, 0, 500),
                    'uploader_id' => $actor->id,
                    'created_at' => now(),
                ]);

                $copy->forceFill(['current_version_id' => $copyVersion->id])->save();
                // Texte, index et aperçu de la copie, comme pour un dépôt.
                ProcessDocumentVersion::dispatch($copyVersion->id);

                if ($status === Document::STATUS_PENDING) {
                    $this->validation->enterCircuit($copy, $actor);
                }

                $this->audit->log(AuditEvent::DocumentCopied, true, details: array_filter([
                    'document' => $copy->auditReference(),
                    'source' => $document->auditReference(),
                    'from' => $source->auditReference(),
                    'to' => $destination->auditReference(),
                    'size_bytes' => $stored['size_bytes'],
                    'status' => Document::STATUS_LABELS[$status],
                    'shared_with_all' => $shared ? true : null,
                ], fn ($value) => $value !== null), actor: $actor);

                return $copy;
            });
        } catch (\Throwable $e) {
            Storage::disk(DocumentStorageService::DISK)->delete($stored['storage_path']);

            throw $e;
        }

        $this->validation->notifyCurrentStep($copy, $actor);

        return $copy;
    }

    /**
     * Métadonnées (INC-07, décisions L1 et L2) : date, tiers, libellé, montant. Aucune nouvelle
     * version ; le nom est recalculé selon X4 (suffixe « -2 » si besoin) ; journal avant et après.
     *
     * @param  array{document_date?: string, tiers?: string|null, label?: string, amount?: int|null}  $data
     */
    public function updateMetadata(Document $document, array $data, User $actor): Document
    {
        $folder = $document->folder;

        if ($folder->is_read_only) {
            throw ValidationException::withMessages(['document' => 'Le document est dans un exercice clôturé ou archivé : il ne peut pas être modifié.']);
        }

        $fields = ['document_date', 'tiers', 'label', 'amount'];
        $before = ['document_date' => $document->document_date?->toDateString(), 'tiers' => $document->tiers, 'label' => $document->label, 'amount' => $document->amount, 'name' => $document->stored_name];

        $next = $before;
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $next[$field] = match ($field) {
                    'tiers' => filled($value) ? mb_substr(trim((string) $value), 0, 120) : null,
                    'label' => mb_substr(trim((string) $value), 0, 160),
                    'amount' => $value === null ? null : (int) $value,
                    default => (string) $value,
                };
            }
        }

        $owner = $folder->isCabinet() ? DocumentNamingService::internalOwner((int) $folder->company_id) : (string) $document->client?->code;
        $extension = $document->currentVersion?->extension ?? pathinfo($document->stored_name, PATHINFO_EXTENSION);
        $name = $this->naming->name($next['document_date'], $owner, (string) $document->type?->code, $next['tiers'], $next['label'], $extension);
        $next['name'] = $name === $document->stored_name ? $name : $this->uniqueName($folder, $name, $document->id);

        $changes = array_filter($next, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

        if ($changes === []) {
            return $document;
        }

        $document->forceFill([
            'document_date' => $next['document_date'],
            'tiers' => $next['tiers'],
            'label' => $next['label'],
            'amount' => $next['amount'],
            'stored_name' => $next['name'],
        ])->save();

        $this->audit->log(AuditEvent::DocumentMetadataUpdated, true, details: [
            'document' => $document->auditReference(),
            'before' => array_intersect_key($before, $changes),
            'after' => $changes,
        ], actor: $actor);

        return $document;
    }

    /**
     * Suppression logique (lot 3.6) : le document part à la corbeille, son fichier est conservé.
     * Aucune suppression définitive tant que les durées de conservation ne sont pas fixées (X6).
     */
    public function trash(Document $document, User $actor, ?string $reason = null): void
    {
        if ($document->folder->is_read_only) {
            throw ValidationException::withMessages(['document' => 'Le document est dans un exercice clôturé : il ne peut pas être supprimé.']);
        }

        if (! PerimeterService::canWrite($actor, $document->folder)) {
            throw ValidationException::withMessages(['document' => 'Votre accès à ce dossier est en consultation seule : le document ne peut pas être supprimé.']);
        }

        $document->forceFill(['deleted_at' => now(), 'deleted_by' => $actor->id])->save();

        $this->audit->log(AuditEvent::DocumentDeleted, true, details: [
            'document' => $document->auditReference(),
            'folder' => $document->folder->auditReference(),
            'reason' => filled($reason) ? mb_substr((string) $reason, 0, 300) : null,
        ], actor: $actor);
    }

    /**
     * Restauration depuis la corbeille (MAN-04), dans son dossier d'origine.
     */
    public function restore(Document $document, User $actor): Document
    {
        $folder = $document->folder;

        if ($folder->is_read_only) {
            throw ValidationException::withMessages(['document' => 'Le dossier d\'origine est en lecture seule (exercice clôturé).']);
        }

        // Un document portant le même nom a pu être déposé depuis : le restauré prend un suffixe.
        $name = $this->uniqueName($folder, $document->stored_name);
        $document->forceFill(['deleted_at' => null, 'deleted_by' => null, 'stored_name' => $name])->save();

        $this->audit->log(AuditEvent::DocumentRestored, true, details: [
            'document' => $document->auditReference(),
            'folder' => $folder->auditReference(),
        ], actor: $actor);

        return $document;
    }

    /**
     * Fichier illisible ou altéré (exigence du 01/12/2026) : journalisé sans contenu ni clé.
     */
    public function logIntegrityFailure(Document $document, DocumentVersion $version, User $actor, string $reason): void
    {
        $this->audit->log(AuditEvent::DocumentIntegrityFailed, false, details: [
            'document' => $document->auditReference(),
            'version' => $version->version_number,
            'key_id' => $version->key_id,
            'reason' => mb_substr($reason, 0, 200),
        ], actor: $actor);
    }

    public function logAccess(Document $document, User $actor, bool $download, ?DocumentVersion $version = null): void
    {
        $this->audit->log($download ? AuditEvent::DocumentDownloaded : AuditEvent::DocumentViewed, true, details: array_filter([
            'document' => $document->auditReference(),
            // Ancienne version téléchargée depuis l'historique (lot 3.3).
            'version' => $version?->version_number,
        ], fn ($value) => $value !== null), actor: $actor);
    }

    /**
     * Rubrique du modèle d'un client pour une clé (« ex/pc/ach » dans l'exercice choisi, « perm/jur », « inbox »).
     */
    private function modelFolder(Client $client, string $target, ?int $exercise): Folder
    {
        $root = Folder::query()->where('client_id', $client->id)->whereNull('parent_id')->first();

        if ($root === null) {
            throw ValidationException::withMessages(['client_id' => 'Le dossier de ce client n\'existe pas encore.']);
        }

        $scope = $root;

        if (str_starts_with($target, DocumentTree::EXERCISE.'/')) {
            $scope = Folder::query()->where('parent_id', $root->id)->where('model_key', DocumentTree::EXERCISE)
                ->where('name', DocumentTree::exerciseName((int) $exercise))->first();

            if ($scope === null) {
                throw ValidationException::withMessages(['exercise' => 'Choisissez un exercice ouvert pour ce client.']);
            }
        }

        $folder = Folder::query()->where('client_id', $client->id)->where('model_key', $target)
            ->withinPath($scope->path)->first();

        if ($folder === null) {
            throw ValidationException::withMessages(['document_type_id' => 'La rubrique de ce type est introuvable pour ce client.']);
        }

        return $folder;
    }

    private function ensureWritable(Folder $folder, User $actor): void
    {
        if (! Gate::forUser($actor)->allows('view', $folder)) {
            throw ValidationException::withMessages(['folder_id' => 'Ce dossier ne fait pas partie de votre périmètre.']);
        }

        // Lot 2.4 (P1) : un accès nominatif en « consultation » ne permet pas de déposer.
        if (! PerimeterService::canWrite($actor, $folder)) {
            throw ValidationException::withMessages(['folder_id' => 'Votre accès à ce dossier est en consultation seule : le dépôt n\'est pas autorisé.']);
        }

        if (! $folder->acceptsDocuments()) {
            throw ValidationException::withMessages(['folder_id' => 'Choisissez une rubrique : ce dossier ne reçoit pas directement de document.']);
        }

        if ($folder->is_read_only) {
            throw ValidationException::withMessages(['folder_id' => 'Ce dossier est en lecture seule (exercice clôturé).']);
        }
    }

    /**
     * Doublon dans le dossier : empreinte HMAC propre à la compagnie (choix 3) ; SHA-256 en clair
     * seulement pour les fichiers antérieurs pas encore migrés.
     */
    private function ensureNotDuplicate(Folder $folder, string $path): void
    {
        $hmac = $this->cipher->contentHmac($path, (int) $folder->company_id);
        $legacy = DocumentVersion::query()->whereNull('content_hmac')->whereNotNull('sha256')
            ->whereHas('document', fn ($q) => $q->where('folder_id', $folder->id))->exists();
        $sha256 = $legacy ? (string) hash_file('sha256', $path) : null;

        $exists = DocumentVersion::query()
            ->where(fn ($q) => $q->where('content_hmac', $hmac)
                ->when($sha256, fn ($q) => $q->orWhere(fn ($l) => $l->whereNull('content_hmac')->where('sha256', $sha256))))
            ->whereHas('document', fn ($q) => $q->where('folder_id', $folder->id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['files' => 'Ce fichier a déjà été déposé dans ce dossier.']);
        }
    }

    /**
     * Antivirus au dépôt (décision T1) : le fichier reçu est lu en flux et transmis à ClamAV, sans
     * copie. Infecté : refus et journal. Antivirus indisponible : « non analysé », réanalysé plus tard.
     */
    private function scanUpload(UploadedFile $file, Folder $folder, User $actor, string $field): string
    {
        $result = $this->scanner->scan($this->uploadChunks((string) $file->getRealPath()));

        if ($result->isInfected()) {
            $this->audit->log(AuditEvent::DocumentVirusDetected, false, details: [
                'file' => mb_substr($file->getClientOriginalName(), 0, 120),
                'folder' => $folder->auditReference(),
                'signature' => $result->signature,
                'moment' => 'dépôt',
            ], actor: $actor);

            throw ValidationException::withMessages([$field => 'Fichier refusé : un virus a été détecté ('.$result->signature.').']);
        }

        return $result->status;
    }

    /**
     * @return \Generator<int, string>
     */
    private function uploadChunks(string $path): \Generator
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            while (! feof($handle) && ($chunk = fread($handle, 1048576)) !== false && $chunk !== '') {
                yield $chunk;
            }
        } finally {
            fclose($handle);
        }
    }

    private function uniqueName(Folder $folder, string $name, ?int $exceptId = null): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $candidate = $name;
        $taken = fn (string $value) => Document::query()->where('folder_id', $folder->id)->where('stored_name', $value)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists();

        for ($i = 2; $taken($candidate); $i++) {
            $candidate = $base.'-'.$i.'.'.$extension;
        }

        return $candidate;
    }
}
