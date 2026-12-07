<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organisation\StoreAccessGrantRequest;
use App\Http\Resources\AccessGrantResource;
use App\Models\AccessGrant;
use App\Models\Client;
use App\Models\Department;
use App\Models\Folder;
use App\Services\Organisation\AccessGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Accès nominatifs (lot 2.4, décisions P1 à P5) : panneau « Périmètre » de la fiche d'un compte.
 * Permission access-grants.manage.
 */
class AccessGrantController extends Controller
{
    public function __construct(private readonly AccessGrantService $grants) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', AccessGrant::class);
        $data = $request->validate(['user_id' => ['required', 'integer']]);

        return AccessGrantResource::collection(
            AccessGrant::query()->where('user_id', $data['user_id'])->with('creator:id,name')->orderByDesc('created_at')->get(),
        );
    }

    /**
     * Périmètres proposés : clients, départements et, pour un client, ses dossiers.
     */
    public function targets(Request $request): JsonResponse
    {
        Gate::authorize('create', AccessGrant::class);
        $clientId = $request->integer('client_id');

        return response()->json([
            'clients' => Client::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'folders' => $clientId > 0
                ? Folder::query()->where('client_id', $clientId)->where('space', 'client')->orderBy('path')->get(['id', 'path', 'level'])
                : [],
            // Rubriques restreintes de l'espace interne et leurs sous-dossiers (07/12/2026) : un accès
            // nominatif les ouvre à un compte qui ne voit pas toute l'organisation.
            'internal_folders' => Folder::query()->where('space', 'cabinet')->where('access_level', 'restreint')
                ->orderBy('path')->get(['id', 'path', 'level']),
        ]);
    }

    public function store(StoreAccessGrantRequest $request): JsonResponse
    {
        Gate::authorize('create', AccessGrant::class);

        $grant = $this->grants->grant($request->validated(), $request->user());

        return (new AccessGrantResource($grant->load('creator')))
            ->additional(['message' => 'Accès attribué.'])
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(Request $request, AccessGrant $grant): JsonResponse
    {
        Gate::authorize('delete', $grant);

        $this->grants->revoke($grant, $request->user());

        return response()->json(['message' => 'Accès retiré.']);
    }
}
