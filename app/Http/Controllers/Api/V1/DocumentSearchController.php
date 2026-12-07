<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\Search\DocumentSearch;
use App\Support\AccessCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Recherche documentaire avancée (série 2, point 20) : tous les documents consultables par le
 * compte (son périmètre et les documents partagés avec lui), par mots et par filtres, page par page,
 * avec l'emplacement, les informations où les mots ont été trouvés et un court extrait du contenu.
 */
class DocumentSearchController extends Controller
{
    public const PER_PAGE = 20;

    public function __construct(private readonly DocumentSearch $search) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->denyPlatform($user);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type_id' => ['nullable', 'integer'],
            'extension' => ['nullable', 'string', 'max:10', 'regex:/^[a-z0-9]+$/i'],
            'space' => ['nullable', Rule::in(['client', 'cabinet'])],
            'client_id' => ['nullable', 'integer'],
            'folder_id' => ['nullable', 'integer'],
            'date_field' => ['nullable', Rule::in(['depot', 'document'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ], [
            'to.after_or_equal' => 'La date de fin doit suivre la date de début.',
        ]);

        $q = trim((string) ($data['q'] ?? ''));
        $filtered = collect($data)->except(['q', 'page', 'date_field'])->filter(fn ($v) => filled($v))->isNotEmpty();

        if (DocumentSearch::terms($q) === [] && ! $filtered) {
            throw ValidationException::withMessages(['q' => 'Saisissez au moins 2 caractères ou choisissez un filtre.']);
        }

        $query = Document::query()->readableBy($user);
        $this->search->apply($query, $q, $user);
        $this->filter($query, $data, $user);

        $total = (clone $query)->count();
        $page = (int) ($data['page'] ?? 1);

        $this->search->orderByRelevance($query, $q);
        $documents = $query->with(['type.category', 'client.departments', 'folder.department', 'currentVersion', 'depositor:id,name'])
            ->orderByDesc('documents.created_at')->orderByDesc('documents.id')
            ->forPage($page, self::PER_PAGE)->get();

        $perimeter = AccessCache::accessibleFolderIds($user);
        $explained = $this->search->explain($documents, $q, (int) $user->company_id, $perimeter);

        return response()->json([
            'q' => $q,
            'data' => $documents->map(function (Document $d) use ($user, $perimeter, $explained, $q) {
                $inFolder = isset($perimeter[(int) $d->folder_id]);
                $matches = $explained[(int) $d->id] ?? [];

                return [
                    'id' => $d->id,
                    'name' => $d->stored_name,
                    'label' => $d->label,
                    'tiers' => $d->tiers,
                    'status' => $d->status,
                    'status_label' => Document::STATUS_LABELS[$d->status] ?? $d->status,
                    'type' => $d->type ? ['id' => $d->type->id, 'code' => $d->type->code, 'name' => $d->type->name] : null,
                    'extension' => $d->currentVersion?->extension,
                    'document_date' => $d->document_date?->toDateString(),
                    'deposited_at' => $d->created_at?->toIso8601String(),
                    'depositor' => $d->depositor?->name,
                    'space' => $d->space,
                    'client' => $d->client ? ['id' => $d->client->id, 'code' => $d->client->code, 'name' => $d->client->name] : null,
                    // Document partagé hors du périmètre : son dossier n'est pas révélé (point 6.1).
                    'shared' => ! $inFolder,
                    'folder' => $inFolder && $d->folder ? [
                        'id' => $d->folder->id,
                        'name' => trim(($d->folder->code ? $d->folder->code.' ' : '').$d->folder->name),
                        'path' => array_values(array_slice(explode('/', (string) $d->folder->path), 1)),
                    ] : null,
                    'matches' => $matches,
                    'excerpt' => in_array('Contenu', $matches, true) ? $this->search->excerpt($d, $q, $user) : null,
                    'can' => ['download' => $user->can('download', $d)],
                ];
            })->values(),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'has_more' => $page * self::PER_PAGE < $total,
            ],
        ]);
    }

    /**
     * Choix proposés par les filtres : types actifs, formats présents parmi les documents
     * consultables, clients visibles (cabinet seulement).
     */
    public function filters(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->denyPlatform($user);

        $extensions = DocumentVersion::query()
            ->whereIn('id', Document::query()->readableBy($user)->whereNotNull('current_version_id')->select('current_version_id'))
            ->whereNotNull('extension')->distinct()->orderBy('extension')->limit(50)->pluck('extension')
            ->map(fn ($e) => strtolower((string) $e))->unique()->values();

        return response()->json([
            'types' => DocumentType::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn (DocumentType $t) => ['id' => $t->id, 'code' => $t->code, 'name' => $t->name])->values(),
            'extensions' => $extensions,
            'clients' => $user->hasOrganizationModule('clients')
                ? Client::query()->visibleTo($user)->orderBy('name')->get(['id', 'code', 'name'])->map(fn (Client $c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name])->values()
                : [],
        ]);
    }

    /**
     * @param  Builder<Document>  $query
     * @param  array<string, mixed>  $data
     */
    private function filter($query, array $data, User $user): void
    {
        if (! empty($data['type_id'])) {
            $query->where('documents.document_type_id', $data['type_id']);
        }

        if (! empty($data['extension'])) {
            $query->whereIn('documents.current_version_id', DocumentVersion::query()->where('extension', strtolower($data['extension']))->select('id'));
        }

        if (! empty($data['space'])) {
            $query->where('documents.space', $data['space']);
        }

        if (! empty($data['client_id'])) {
            $query->where('documents.client_id', $data['client_id']);
        }

        // Un dossier et tous ses sous-dossiers, parmi ceux du compte.
        if (! empty($data['folder_id'])) {
            $folder = Folder::query()->findOrFail($data['folder_id']);
            Gate::forUser($user)->authorize('view', $folder);
            $query->whereIn('documents.folder_id', Folder::query()->accessibleTo($user)->withinPath($folder->path)->select('folders.id'));
        }

        $column = ($data['date_field'] ?? 'depot') === 'document' ? 'documents.document_date' : 'documents.created_at';

        if (! empty($data['from'])) {
            $query->whereDate($column, '>=', $data['from']);
        }

        if (! empty($data['to'])) {
            $query->whereDate($column, '<=', $data['to']);
        }
    }

    private function denyPlatform(User $user): void
    {
        if ($user->isPlatformAccount()) {
            throw new AccessDeniedHttpException('Le compte de la plateforme n\'accède pas au contenu documentaire.');
        }
    }
}
