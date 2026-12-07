<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Folders\StoreFolderRequest;
use App\Http\Resources\FolderResource;
use App\Models\Folder;
use App\Services\Organisation\FolderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Arborescence documentaire (lot 2.2).
 *
 * Consultation filtrée par FolderPolicy (espaces restreints et dossiers clients).
 * Création de dossiers libres avec folders.create, dans la limite des 4 niveaux.
 */
class FolderController extends Controller
{
    public function __construct(private readonly FolderService $folders) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Folder::class);

        $filters = $request->validate([
            'parent_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $parent = null;

        if (isset($filters['parent_id'])) {
            $parent = Folder::findOrFail($filters['parent_id']);
            Gate::authorize('view', $parent);
            $query = $parent->children();
        } else {
            $query = Folder::query()->whereNull('parent_id');
        }

        $folders = $query
            ->visibleTo($user)
            ->with('client:id,code,name')
            ->withCount(['children' => fn (Builder $query) => $query->visibleTo($user)])
            ->orderBy('path')
            ->get();

        return FolderResource::collection($folders)->additional([
            'parent' => $parent ? new FolderResource($parent) : null,
            'breadcrumb' => $parent ? $this->breadcrumb($parent) : [],
        ]);
    }

    public function show(Request $request, Folder $folder): FolderResource
    {
        Gate::authorize('view', $folder);

        $user = $request->user();

        $folder->load([
            'client:id,code,name',
            'children' => fn ($query) => $query->visibleTo($user),
        ])->loadCount(['children' => fn (Builder $query) => $query->visibleTo($user)]);

        return (new FolderResource($folder))->additional([
            'breadcrumb' => $this->breadcrumb($folder),
        ]);
    }

    public function store(StoreFolderRequest $request): JsonResponse
    {
        // Rubrique de premier niveau de l'Espace Cabinet (décisions D1 à D3 du 01/12/2026).
        if (! $request->filled('parent_id')) {
            $user = $request->user();

            if ($user->isPlatformAccount() || ! Folder::query()->visibleTo($user)->where('space', 'cabinet')->exists()) {
                throw new AccessDeniedHttpException('Vous n\'avez pas accès à l\'Espace Cabinet.');
            }

            $folder = $this->folders->createCabinetRubric((int) $user->company_id, (string) $request->input('name'), $user, $request->input('access_level'));

            return (new FolderResource($folder))
                ->additional(['message' => 'Rubrique créée.'])
                ->response()
                ->setStatusCode(201);
        }

        $parent = Folder::findOrFail($request->integer('parent_id'));

        Gate::authorize('create', [$parent]);

        $folder = $this->folders->create($parent, (string) $request->input('name'), $request->user());

        return (new FolderResource($folder))
            ->additional(['message' => 'Dossier créé.'])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Fil d'Ariane du dossier, de l'espace racine jusqu'au dossier courant.
     *
     * @return list<array{id: int, name: string, path: string}>
     */
    /**
     * Renomme un dossier (décision X2).
     */
    public function update(Request $request, Folder $folder): FolderResource
    {
        Gate::authorize('manage', $folder);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']], ['name.required' => 'Indiquez un nom.']);

        return (new FolderResource($this->folders->rename($folder, $data['name'], $request->user())))
            ->additional(['message' => 'Dossier renommé.']);
    }

    /**
     * Déplace un dossier ajouté, avec son contenu.
     */
    public function move(Request $request, Folder $folder): FolderResource
    {
        Gate::authorize('manage', $folder);
        $data = $request->validate(['destination_id' => ['required', 'integer'], 'confirm_share' => ['sometimes', 'boolean']]);
        $destination = Folder::query()->findOrFail($data['destination_id']);
        Gate::authorize('view', $destination);

        return (new FolderResource($this->folders->move($folder, $destination, $request->user(), (bool) ($data['confirm_share'] ?? false))))
            ->additional(['message' => 'Dossier déplacé.']);
    }

    /**
     * Supprime un dossier ajouté vide.
     */
    public function destroy(Request $request, Folder $folder): JsonResponse
    {
        Gate::authorize('manage', $folder);
        $this->folders->delete($folder, $request->user());

        return response()->json(['message' => 'Dossier supprimé.']);
    }

    private function breadcrumb(Folder $folder): array
    {
        $paths = [];
        $current = '';

        foreach (explode('/', $folder->path) as $segment) {
            $current = $current === '' ? $segment : $current.'/'.$segment;
            $paths[] = $current;
        }

        return Folder::query()
            ->whereIn('path', $paths)
            ->orderBy('depth')
            ->get(['id', 'name', 'path'])
            ->map(fn (Folder $ancestor) => [
                'id' => $ancestor->id,
                'name' => $ancestor->name,
                'path' => $ancestor->path,
            ])
            ->values()
            ->all();
    }
}
