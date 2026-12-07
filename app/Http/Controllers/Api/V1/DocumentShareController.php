<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\User;
use App\Services\Organisation\DocumentShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Partage nominatif des documents (08/12/2026, série 2, point 6.1) : consultation seule, distinct
 * de la transmission pour validation.
 */
class DocumentShareController extends Controller
{
    public function __construct(private readonly DocumentShareService $shares) {}

    /**
     * Collaborateurs de l'organisation proposés au partage (nom, département, rôle).
     */
    public function recipients(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isPlatformAccount()
            || ! ($user->checkPermissionTo(PermissionName::DocumentsUpload->value) || $user->checkPermissionTo(PermissionName::DocumentsEdit->value))) {
            throw new AccessDeniedHttpException("Le partage de documents n'est pas autorisé pour votre profil.");
        }

        return response()->json([
            'data' => $this->shares->recipients($user)->map(fn (User $u) => self::person($u))->all(),
            'max' => DocumentShare::MAX_RECIPIENTS,
        ]);
    }

    /**
     * Documents partagés avec le compte connecté (« Partagés avec moi »).
     */
    public function sharedWithMe(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isPlatformAccount()) {
            throw new AccessDeniedHttpException("Le compte de la plateforme n'accède pas au contenu documentaire.");
        }

        $shares = DocumentShare::query()->where('user_id', $user->id)
            ->whereHas('document')
            ->with(['sharer:id,name', 'document' => fn ($q) => $q->with(['client', 'type', 'depositor', 'currentVersion'])])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(25);

        return response()->json([
            'data' => $shares->getCollection()->map(fn (DocumentShare $share) => [
                'document' => (new DocumentResource($share->document))->resolve($request),
                'shared_by' => $share->sharer?->name,
                'shared_at' => $share->created_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'current_page' => $shares->currentPage(),
                'last_page' => $shares->lastPage(),
                'per_page' => $shares->perPage(),
                'total' => $shares->total(),
                'from' => $shares->firstItem(),
                'to' => $shares->lastItem(),
            ],
        ]);
    }

    /**
     * Destinataires d'un document : visible par ceux qui peuvent le partager.
     */
    public function index(Document $document): JsonResponse
    {
        Gate::authorize('share', $document);

        return response()->json([
            'data' => $document->shares()->with(['user.department:id,name', 'user.roles:id,name', 'sharer:id,name'])->orderBy('created_at')->get()
                ->map(fn (DocumentShare $s) => self::person($s->user) + [
                    'shared_by' => $s->sharer?->name,
                    'shared_at' => $s->created_at?->toIso8601String(),
                ])->all(),
        ]);
    }

    public function store(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('share', $document);
        $data = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:'.DocumentShare::MAX_RECIPIENTS],
            'user_ids.*' => ['integer', 'distinct'],
        ], ['user_ids.required' => 'Choisissez au moins un destinataire.']);

        $added = $this->shares->share($document, $data['user_ids'], $request->user());

        return response()->json([
            'data' => $added->map(fn (User $u) => self::person($u))->all(),
            'message' => $added->isEmpty()
                ? 'Ces collaborateurs avaient déjà accès au document.'
                : 'Document partagé avec '.$added->count().' collaborateur(s), en consultation.',
        ]);
    }

    public function destroy(Request $request, Document $document, User $user): JsonResponse
    {
        Gate::authorize('share', $document);
        $this->shares->revoke($document, $user, $request->user());

        return response()->json(['message' => 'Partage retiré.']);
    }

    /**
     * @return array{id: int, name: string, department: string|null, role: string|null}
     */
    public static function person(User $user): array
    {
        $role = $user->roles->first()?->name;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'department' => $user->department?->name,
            'role' => $role !== null ? (RoleName::tryFrom($role)?->label() ?? $role) : null,
        ];
    }
}
