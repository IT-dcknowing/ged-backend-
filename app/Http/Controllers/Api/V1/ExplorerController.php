<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\FolderKind;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Models\ValidationCircuit;
use App\Services\Documents\Processing\TextIndex;
use App\Services\Organisation\CompanySettingsService;
use App\Services\Organisation\DocumentReferentialService;
use App\Services\Organisation\DocumentStorageService;
use App\Services\Organisation\FolderService;
use App\Support\DocumentTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Explorateur documentaire (maquette du module documents) : Espace Clients et Espace Cabinet.
 */
class ExplorerController extends Controller
{
    public function __construct(
        private readonly FolderService $folders,
        private readonly DocumentReferentialService $referential,
    ) {}

    /**
     * Clients du périmètre, avec le nombre de documents « À classer ».
     */
    public function clients(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->denyPlatform($user);

        $clients = Client::query()->visibleTo($user)->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $inbox = Folder::query()->whereIn('client_id', $clients->pluck('id'))->where('kind', FolderKind::Inbox)
            ->withCount('documents')->pluck('documents_count', 'client_id');
        $years = Folder::query()->whereIn('client_id', $clients->pluck('id'))->where('model_key', DocumentTree::EXERCISE)
            ->get(['client_id', 'name'])->groupBy('client_id')
            ->map(fn ($rows) => $rows->map(fn (Folder $f) => (int) substr($f->name, 3))->sortDesc()->values());

        return response()->json([
            'data' => $clients->map(fn (Client $client) => [
                'id' => $client->id,
                'code' => $client->code,
                'name' => $client->name,
                'inbox_count' => (int) ($inbox[$client->id] ?? 0),
                'exercises' => $years[$client->id] ?? [],
            ])->values(),
            'meta' => ['cabinet' => Folder::query()->visibleTo($user)->where('space', 'cabinet')->exists()],
        ]);
    }

    /**
     * Arborescence visible d'un client ou de l'Espace Cabinet (liste à plat, triée), avec les actions permises.
     */
    public function tree(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->denyPlatform($user);

        $data = $request->validate([
            'space' => ['required', Rule::in(['client', 'cabinet'])],
            'client_id' => ['required_if:space,client', 'nullable', 'integer'],
        ]);

        $this->ensureSpaceAvailable($user, $data['space']);
        $query = Folder::query()->visibleTo($user)->where('space', $data['space']);

        if ($data['space'] === 'client') {
            $client = Client::query()->visibleTo($user)->findOrFail($data['client_id']);
            $this->folders->createForClient($client);
            $query->where('client_id', $client->id);
        }

        $folders = $query->withCount('documents')->orderBy('depth')->orderBy('position')->orderBy('name')->get();
        $visibleIds = $folders->pluck('id')->flip();
        $canManage = $user->checkPermissionTo(PermissionName::FoldersCreate->value);

        return response()->json([
            'data' => $folders
                // Un dossier dont le parent est masqué (restreint) n'est pas affiché.
                ->filter(fn (Folder $f) => $f->parent_id === null || $visibleIds->has($f->parent_id))
                ->map(fn (Folder $f) => $this->present($f, $canManage))
                ->values(),
            'meta' => [
                'max_level' => $data['space'] === 'cabinet' ? DocumentTree::CABINET_MAX_LEVEL : DocumentTree::CLIENT_MAX_LEVEL,
                'can_upload' => $user->checkPermissionTo(PermissionName::DocumentsUpload->value),
                'can_manage_folders' => $canManage,
                // Décision D1 : nouvelle rubrique de premier niveau dans l'Espace Cabinet.
                'can_add_rubric' => $data['space'] === 'cabinet' && $canManage && ! $user->isPlatformAccount(),
            ],
        ]);
    }

    /**
     * Types du dépôt guidé, avec leur dossier de rangement.
     */
    public function types(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->denyPlatform($user);

        // Organisation sans aucun type (référentiel jamais posé, par exemple une base de production
        // reprise sans « db:seed ») : la liste de départ est créée ici, sans toucher aux types existants.
        if (! DocumentType::query()->exists()) {
            $this->referential->seedForCompany((int) $user->company_id);
        }

        // Types désactivés (Paramètres) : absents du dépôt guidé.
        $types = DocumentType::query()->where('is_active', true)->with('category:id,name')->orderBy('position')->orderBy('name')->get();

        // Circuit suivi (série 2, points 4 et 6.1) : affiché dans le dépôt, distinct du partage.
        $circuits = $types->contains('requires_validation', true)
            ? ValidationCircuit::query()->with('steps')->get()->keyBy('id')
            : collect();
        $default = $types->contains(fn (DocumentType $t) => $t->requires_validation && $t->validation_circuit_id === null)
            ? ValidationCircuit::defaultFor((int) $user->company_id)->load('steps')
            : null;
        $circuit = function (DocumentType $t) use ($circuits, $default): ?array {
            $c = $t->requires_validation ? ($circuits->get($t->validation_circuit_id) ?? $default ?? $circuits->firstWhere('is_default', true)) : null;

            return $c ? ['name' => $c->name, 'steps' => $c->steps->pluck('label')->all()] : null;
        };

        return response()->json(['data' => $types->map(fn (DocumentType $t) => [
            'id' => $t->id,
            'code' => $t->code,
            'name' => $t->name,
            'group' => $t->category?->name,
            'space' => $t->space,
            'target' => $t->target,
            'cabinet_only' => (bool) $t->cabinet_only,
            'requires_validation' => (bool) $t->requires_validation,
            'circuit' => $circuit($t),
        ])->values(),
            // Formats acceptés par l'organisation (Paramètres) : rappel affiché dans le dépôt.
            'formats' => app(DocumentStorageService::class)->allowedFormats((int) $user->company_id),
            'max_mb' => min(intdiv(app(CompanySettingsService::class)->maxBytes((int) $user->company_id), 1024 * 1024), intdiv(DocumentStorageService::MAX_BYTES, 1024 * 1024)),
        ]);
    }

    /**
     * Documents d'un dossier, ou résultat d'une recherche dans un espace.
     */
    public function documents(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $this->denyPlatform($user);

        $data = $request->validate([
            'folder_id' => ['nullable', 'integer'],
            'space' => ['nullable', Rule::in(['client', 'cabinet'])],
            'client_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $query = Document::query()->visibleTo($user)->with(['client', 'type', 'depositor', 'validator', 'folder', 'currentVersion']);

        if (! empty($data['folder_id'])) {
            Gate::authorize('view', Folder::query()->findOrFail($data['folder_id']));
            $query->where('folder_id', $data['folder_id']);
        } else {
            // Entreprise : l'espace interne par défaut ; l'espace des clients lui est refusé.
            $space = $data['space'] ?? ($user->hasOrganizationModule('clients') ? 'client' : 'cabinet');
            $this->ensureSpaceAvailable($user, $space);
            $query->where('space', $space)
                ->when($data['client_id'] ?? null, fn ($q, $id) => $q->where('client_id', $id));
        }

        if (filled($data['q'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($data['q'])).'%';
            // Étape 3 (T3) : aussi dans le contenu des fichiers (index de mots chiffrés).
            $content = app(TextIndex::class)->matchingIds((string) $data['q'], (int) $request->user()->company_id);
            $query->where(fn ($q) => $q->whereRaw('lower(stored_name) like ?', [$term])
                ->orWhereRaw('lower(label) like ?', [$term])
                ->orWhereRaw('lower(tiers) like ?', [$term])
                ->when($content, fn ($w) => $w->orWhereIn('id', $content)));
        }

        return DocumentResource::collection($query->orderByDesc('document_date')->orderByDesc('id')->limit(500)->get());
    }

    /**
     * Corbeille d'un client ou de l'Espace Cabinet : documents supprimés logiquement, dans des
     * dossiers visibles par le compte, les plus récents d'abord (lot 3.6).
     */
    public function trash(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $this->denyPlatform($user);

        $data = $request->validate([
            'space' => ['required', Rule::in(['client', 'cabinet'])],
            'client_id' => ['required_if:space,client', 'nullable', 'integer'],
        ]);

        $documents = Document::withoutGlobalScope('not_deleted')
            ->whereNotNull('deleted_at')
            ->visibleTo($user)
            ->where('space', $data['space'])
            ->when($data['space'] === 'client', fn ($q) => $q->where('client_id', $data['client_id']))
            ->with(['client', 'type', 'depositor', 'validator', 'folder', 'deleter', 'currentVersion'])
            ->orderByDesc('deleted_at')
            ->limit(500)
            ->get();

        return DocumentResource::collection($documents);
    }

    /**
     * Le compte de la plateforme n'accède à aucun contenu documentaire (D4).
     */
    /**
     * Espace des clients : réservé aux organisations de type cabinet (02/12/2026).
     */
    private function ensureSpaceAvailable(User $user, ?string $space): void
    {
        if ($space === 'client' && ! $user->hasOrganizationModule('clients')) {
            throw new AccessDeniedHttpException('L\'espace des clients n\'existe pas pour une organisation de type « Entreprise ».');
        }
    }

    private function denyPlatform(User $user): void
    {
        if ($user->isPlatformAccount()) {
            throw new AccessDeniedHttpException('Le compte de la plateforme n\'accède pas au contenu documentaire.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Folder $folder, bool $canManage): array
    {
        $max = $this->folders->maxLevel($folder);
        $free = $folder->kind === FolderKind::Free;

        return [
            'id' => $folder->id,
            'parent_id' => $folder->parent_id,
            'name' => $folder->name,
            'code' => $folder->code,
            'kind' => $folder->kind->value,
            'model_key' => $folder->model_key,
            'level' => $folder->level,
            'restricted' => $folder->permission !== null,
            // Confidentialité (07/12/2026) : « tous » ou « restreint » pour l'espace interne.
            'access_level' => $folder->access_level,
            'read_only' => $folder->is_read_only,
            'custom' => $free,
            'documents_count' => (int) $folder->documents_count,
            'accepts_documents' => $folder->acceptsDocuments() && ! $folder->is_read_only,
            'can' => [
                'add_folder' => $canManage && $folder->kind !== FolderKind::Inbox && ! $folder->is_read_only && $folder->level < $max,
                'rename' => $canManage && $folder->isRenamable(),
                'move' => $canManage && $free,
                'delete' => $canManage && $free,
            ],
        ];
    }
}
