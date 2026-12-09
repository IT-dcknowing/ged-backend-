<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Http\Resources\DocumentVersionResource;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\Crypto\DocumentIntegrityException;
use App\Services\Documents\Processing\ScanResult;
use App\Services\Organisation\DocumentService;
use App\Services\Organisation\DocumentShareService;
use App\Services\Organisation\DocumentStorageService;
use App\Services\Organisation\DocumentValidationService;
use App\Services\Security\AuditLogger;
use App\Support\AccessCache;
use App\Support\FileFormats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Documents de l'Explorateur (lot 3.2) : dépôt guidé, fiche, visionneuse, téléchargement, déplacement,
 * versions (lot 3.3).
 */
class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly DocumentStorageService $storage,
        private readonly DocumentShareService $shares,
        private readonly DocumentValidationService $validation,
    ) {}

    /**
     * Dépôt d'un ou plusieurs fichiers (multipart/form-data).
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Document::class);

        $data = $request->validate([
            'space' => ['required', Rule::in(['client', 'cabinet'])],
            'client_id' => ['required_if:space,client', 'nullable', 'integer'],
            'document_type_id' => ['required', 'integer'],
            'exercise' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'folder_id' => ['nullable', 'integer'],
            'document_date' => ['required', 'date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'tiers' => ['nullable', 'string', 'max:120'],
            'label' => ['nullable', 'string', 'max:160'],
            'amount' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['required', 'file'],
            // Type soumis à validation : « 0 » garde le dépôt en brouillon (soumis par défaut).
            'submit' => ['nullable', 'boolean'],
            // Partage nominatif (série 2, point 6.1) : consultation seule, distinct de la validation.
            'share_with' => ['nullable', 'array', 'max:'.DocumentShare::MAX_RECIPIENTS],
            'share_with.*' => ['integer', 'distinct',
                Rule::exists('users', 'id')->where('company_id', $request->user()->company_id)->where('is_active', true)],
            // Valideurs choisis (09/12/2026, facultatif) : contrôlés ensuite pour le dossier de destination.
            'validators' => ['nullable', 'array', 'max:'.DocumentValidationService::MAX_DESIGNATED],
            'validators.*' => ['integer', 'distinct'],
        ], [
            'validators.max' => DocumentValidationService::MAX_DESIGNATED.' valideurs au plus.',
            'share_with.max' => 'Vingt destinataires au plus.',
            'share_with.*.exists' => 'Destinataire inconnu ou hors de votre organisation.',
            'client_id.required_if' => 'Choisissez le client.',
            'document_type_id.required' => 'Précisez le type de document.',
            'files.required' => 'Ajoutez au moins un fichier.',
            'files.max' => 'Vingt fichiers au plus par dépôt.',
        ]);

        $folder = $this->documents->resolveTarget($data, $request->user());
        $documents = $this->documents->deposit($folder, $data['files'], $data, $request->user());

        if (! empty($data['share_with'])) {
            foreach ($documents as $document) {
                $this->shares->share($document, $data['share_with'], $request->user());
            }
        }

        return response()->json([
            'data' => DocumentResource::collection(collect($documents)->each->load(['client', 'type', 'depositor', 'currentVersion'])),
            'folder_id' => $folder->id,
            'message' => count($documents).' document(s) déposé(s).',
        ], 201);
    }

    /**
     * Valideurs possibles d'un document déposé dans ce dossier (09/12/2026) : comptes qui ont le
     * droit de valider et accès au dossier, sauf le déposant.
     */
    public function validators(Request $request): JsonResponse
    {
        Gate::authorize('create', Document::class);
        $data = $request->validate(['folder_id' => ['required', 'integer']]);
        $user = $request->user();

        $folder = Folder::query()->find($data['folder_id']);
        if ($folder === null || ! isset(AccessCache::accessibleFolderIds($user)[(int) $folder->id])) {
            throw new NotFoundHttpException('Dossier introuvable.');
        }

        return response()->json([
            'data' => $this->validation->eligibleFor($folder, $user)->load(['roles', 'department'])
                ->map(fn (User $u) => DocumentShareController::person($u))->values()->all(),
            'max' => DocumentValidationService::MAX_DESIGNATED,
        ]);
    }

    public function show(Document $document): DocumentResource
    {
        Gate::authorize('view', $document);

        return new DocumentResource($document->load(['client', 'type', 'depositor', 'currentVersion']));
    }

    /**
     * Visionneuse : fichier affiché dans le navigateur (formats sûrs uniquement).
     */
    public function preview(Request $request, Document $document): StreamedResponse|JsonResponse
    {
        Gate::authorize('view', $document);
        $version = $document->currentVersion;

        // Fichier Office : aperçu PDF produit par LibreOffice (étape 3, décision T2), s'il existe.
        $converted = $version !== null && ! DocumentStorageService::previewable($version->mime_type, $version->extension) && $version->preview_status === 'disponible';

        if ($version === null || (! DocumentStorageService::previewable($version->mime_type, $version->extension) && ! $converted) || ! $this->storage->exists($version->storage_path)) {
            return response()->json(['message' => 'Aperçu indisponible pour ce format : téléchargez le document.', 'code' => 'PREVIEW_UNAVAILABLE'], 422);
        }

        if ($converted) {
            return $this->streamVersion($request, $document, $version->setRelation('document', $document), HeaderUtils::DISPOSITION_INLINE,
                pathinfo($document->stored_name, PATHINFO_FILENAME).'.pdf', false, [], true);
        }

        $headers = [];
        // La visionneuse PDF intégrée du navigateur ne s'affiche pas dans un document « sandbox » :
        // la politique stricte s'applique aux images et au texte.
        if ($version->mime_type !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";
        }

        return $this->streamVersion($request, $document, $version->setRelation('document', $document), HeaderUtils::DISPOSITION_INLINE, $document->stored_name, false, $headers);
    }

    public function download(Request $request, Document $document): StreamedResponse|JsonResponse
    {
        Gate::authorize('download', $document);
        $version = $document->currentVersion;

        if ($version === null || ! $this->storage->exists($version->storage_path)) {
            return response()->json(['message' => 'Le fichier est introuvable.', 'code' => 'FILE_MISSING'], 404);
        }

        return $this->streamVersion($request, $document, $version->setRelation('document', $document), HeaderUtils::DISPOSITION_ATTACHMENT, $document->stored_name, true);
    }

    /**
     * Restitution sécurisée d'un fichier (exigence du 01/12/2026) : déchiffrement en flux côté
     * serveur, après authentification et contrôle des droits (déjà faits par l'appelant). L'en-tête
     * et le premier bloc sont vérifiés AVANT d'envoyer la réponse ; un bloc altéré plus loin
     * interrompt l'envoi (le navigateur constate un transfert incomplet). Chaque refus est journalisé.
     *
     * @param  array<string, string>  $extraHeaders
     */
    private function streamVersion(Request $request, Document $document, DocumentVersion $version, string $disposition, string $fileName, bool $download, array $extraHeaders = [], bool $converted = false): StreamedResponse|JsonResponse
    {
        // Fichier infecté (antivirus, décision T1) : jamais restitué.
        if ($version->scan_status === ScanResult::INFECTED) {
            return response()->json([
                'message' => 'Ce fichier contient un virus : il est bloqué et ne peut être ni affiché ni téléchargé.',
                'code' => 'FILE_INFECTED',
            ], 409);
        }

        // Antivirus obligatoire : un fichier pas encore analysé attend sa réanalyse.
        if (ScanResult::withheld($version->scan_status)) {
            return response()->json([
                'message' => 'Ce fichier n\'a pas encore été vérifié par l\'antivirus : il sera disponible après l\'analyse. Réessayez dans quelques minutes.',
                'code' => 'FILE_NOT_SCANNED',
            ], 409);
        }

        $chunks = fn (?int $max = null) => $converted ? $this->storage->previewChunks($version, $max) : $this->storage->chunks($version, $max);

        try {
            foreach ($chunks(1) as $ignored) {
                // Contrôle préalable : en-tête et premier bloc authentifiés avant d'envoyer la réponse.
            }
        } catch (DocumentIntegrityException $e) {
            $this->documents->logIntegrityFailure($document, $version, $request->user(), $e->getMessage());

            return response()->json([
                'message' => 'Le fichier stocké est illisible ou a été altéré : il ne peut pas être restitué. Le Responsable GED est invité à vérifier les sauvegardes.',
                'code' => 'FILE_INTEGRITY',
            ], 409);
        }

        $this->documents->logAccess($document, $request->user(), $download, $download && $version->id !== $document->current_version_id ? $version : null);

        // Contenu actif (HTML, SVG) : toujours livré comme fichier binaire à enregistrer, jamais
        // interprété par le navigateur dans l'origine de l'application (04/12/2026).
        $active = ! $converted && FileFormats::isActive((string) $version->extension);
        $headers = $extraHeaders + [
            'Content-Type' => $converted ? 'application/pdf' : ($active ? 'application/octet-stream' : $version->mime_type),
            'Content-Length' => (string) ($converted ? $version->preview_size_bytes : $version->size_bytes),
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $fileName, Str::ascii($fileName) ?: 'document'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];

        if ($download) {
            $headers['Content-Security-Policy'] ??= "default-src 'none'; sandbox";
        }

        return response()->stream(function () use ($document, $version, $request, $chunks) {
            try {
                foreach ($chunks() as $chunk) {
                    echo $chunk;
                    flush();
                }
            } catch (DocumentIntegrityException $e) {
                $this->documents->logIntegrityFailure($document, $version, $request->user(), $e->getMessage());
            }
        }, 200, $headers);
    }

    /**
     * Métadonnées d'un document (INC-07, décisions L1 et L2) : date, tiers, libellé, montant.
     * Pas de nouvelle version ; le nom est recalculé ; journal avant et après.
     */
    public function update(Request $request, Document $document): DocumentResource
    {
        Gate::authorize('updateMetadata', $document);
        $data = $request->validate([
            'document_date' => ['sometimes', 'required', 'date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'tiers' => ['sometimes', 'nullable', 'string', 'max:120'],
            'label' => ['sometimes', 'required', 'string', 'min:2', 'max:160'],
            'amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999999999'],
        ], ['label.required' => 'Le libellé est obligatoire.']);
        $fromSuggestions = $request->boolean('from_suggestions');

        $document = $this->documents->updateMetadata($document, $data, $request->user());

        // Étape 3 (T4) : valeurs détectées acceptées par l'utilisateur, tracées en plus du journal habituel.
        if ($fromSuggestions) {
            app(AuditLogger::class)->log(AuditEvent::DocumentSuggestionsApplied, true, details: [
                'document' => $document->auditReference(),
                'fields' => array_keys($data),
            ], actor: $request->user());
        }

        return new DocumentResource($document->load(['client', 'type', 'depositor', 'validator', 'currentVersion']));
    }

    /**
     * Motif : obligatoire (10 caractères au moins) pour un document validé (décision L3).
     *
     * @return list<string>
     */
    private function reasonRules(Document $document): array
    {
        return $document->status === Document::STATUS_APPROVED
            ? ['required', 'string', 'min:10', 'max:300']
            : ['nullable', 'string', 'max:300'];
    }

    /**
     * @return array<string, string>
     */
    private function reasonMessages(): array
    {
        return [
            'reason.required' => 'Document validé : le motif est obligatoire.',
            'reason.min' => 'Le motif doit compter au moins 10 caractères.',
        ];
    }

    /**
     * Historique des versions, de la plus récente à la plus ancienne (lot 3.3).
     */
    public function versions(Document $document): AnonymousResourceCollection
    {
        Gate::authorize('view', $document);

        $versions = $document->versions()->with('uploader')->get()->each->setRelation('document', $document);

        return DocumentVersionResource::collection($versions);
    }

    /**
     * Nouvelle version depuis la fiche (lot 3.3, RG-09) : un fichier et une note obligatoire.
     */
    public function addVersion(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('addVersion', $document);

        $data = $request->validate([
            'file' => ['required', 'file'],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'file.required' => 'Choisissez le fichier de la nouvelle version.',
            'note.required' => 'Décrivez brièvement la modification apportée.',
            'note.min' => 'La note de version doit compter au moins 5 caractères.',
        ]);

        $document = $this->documents->addVersion($document, $data['file'], $data['note'], $request->user());

        return response()->json([
            'data' => new DocumentResource($document->load(['client', 'type', 'depositor', 'currentVersion'])),
            'message' => 'Version '.$document->versions_count.' enregistrée.',
        ], 201);
    }

    /**
     * Restauration d'une ancienne version (étape 2, décision B3) : copie re-chiffrée en nouvelle
     * version, même droit qu'une nouvelle version, commentaire facultatif.
     */
    public function restoreVersion(Request $request, Document $document, int $version): JsonResponse
    {
        Gate::authorize('addVersion', $document);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:300']]);
        $item = $document->versions()->whereKey($version)->firstOrFail();

        try {
            $document = $this->documents->restoreVersion($document, $item, $data['comment'] ?? null, $request->user());
        } catch (DocumentIntegrityException $e) {
            $this->documents->logIntegrityFailure($document, $item, $request->user(), $e->getMessage());

            return response()->json([
                'message' => 'Le fichier de cette version est illisible ou a été altéré : il ne peut pas être restauré.',
                'code' => 'FILE_INTEGRITY',
            ], 409);
        }

        return response()->json([
            'data' => new DocumentResource($document->load(['client', 'type', 'depositor', 'currentVersion'])),
            'message' => 'Version '.$item->version_number.' restaurée en version '.$document->versions_count.'.',
        ], 201);
    }

    /**
     * Téléchargement d'une version de l'historique (documents.download, journalisé).
     */
    public function downloadVersion(Request $request, Document $document, int $version): StreamedResponse|JsonResponse
    {
        Gate::authorize('download', $document);
        $item = $document->versions()->whereKey($version)->firstOrFail()->setRelation('document', $document);

        if (! $this->storage->exists($item->storage_path)) {
            return response()->json(['message' => 'Le fichier est introuvable.', 'code' => 'FILE_MISSING'], 404);
        }

        return $this->streamVersion($request, $document, $item, HeaderUtils::DISPOSITION_ATTACHMENT, $this->versionFileName($item), true);
    }

    /**
     * Nom du fichier d'une ancienne version : « _v2 » avant l'extension, pour ne pas la confondre
     * avec la version courante une fois téléchargée.
     */
    private function versionFileName(DocumentVersion $version): string
    {
        if ($version->id === $version->document->current_version_id) {
            return $version->stored_name;
        }

        return pathinfo($version->stored_name, PATHINFO_FILENAME).'_v'.$version->version_number.'.'.$version->extension;
    }

    /**
     * Suppression logique : le document part à la corbeille (lot 3.6).
     */
    public function destroy(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('delete', $document);
        $data = $request->validate(['reason' => $this->reasonRules($document)], $this->reasonMessages());

        $this->documents->trash($document, $request->user(), $data['reason'] ?? null);

        return response()->json(['message' => 'Document placé dans la corbeille.']);
    }

    /**
     * Restauration depuis la corbeille, dans le dossier d'origine (MAN-04).
     */
    public function restore(Request $request, int $id): DocumentResource
    {
        $document = Document::withoutGlobalScope('not_deleted')->whereNotNull('deleted_at')->findOrFail($id);
        Gate::authorize('restore', $document);

        $document = $this->documents->restore($document, $request->user());

        return new DocumentResource($document->load(['client', 'type', 'depositor', 'currentVersion']));
    }

    public function move(Request $request, Document $document): DocumentResource
    {
        Gate::authorize('move', $document);
        $data = $request->validate([
            'destination_id' => ['required', 'integer'],
            'reason' => $this->reasonRules($document),
            'confirm_share' => ['sometimes', 'boolean'],
        ], $this->reasonMessages());
        $destination = Folder::query()->findOrFail($data['destination_id']);

        $document = $this->documents->move($document, $destination, $request->user(), $data['reason'] ?? null, (bool) ($data['confirm_share'] ?? false));

        return new DocumentResource($document->load(['client', 'type', 'depositor', 'currentVersion']));
    }
}
