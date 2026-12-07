<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\DocumentDecision;
use App\Models\User;
use App\Services\Organisation\DocumentValidationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Validations (maquette : vValidations).
 *
 * - Valideur (documents.validate) : documents de son périmètre de validation, onglets En attente,
 *   En cours de vérification, Validés, Rejetés, plus ses propres brouillons.
 * - Autres comptes : « Mes dépôts et validations », suivi de leurs propres dépôts.
 */
class ValidationController extends Controller
{
    private const VALIDATOR_TABS = ['attente', 'verification', 'valide', 'correction', 'rejete', 'brouillon'];

    private const DEPOSITOR_TABS = ['mes', 'attente', 'verification', 'valide', 'correction', 'rejete', 'brouillon'];

    public function __construct(private readonly DocumentValidationService $validation) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->denyPlatform($user);
        $validator = $this->isValidator($user);
        $tabs = $validator ? self::VALIDATOR_TABS : self::DEPOSITOR_TABS;

        $data = $request->validate(['tab' => ['nullable', Rule::in($tabs)]]);
        $tab = $data['tab'] ?? $tabs[0];

        $documents = $this->tabQuery($user, $validator, $tab)
            ->with(['client.departments', 'type', 'depositor', 'validator', 'folder', 'currentVersion'])
            ->orderByDesc('submitted_at')
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        $counts = collect($tabs)->mapWithKeys(fn ($t) => [$t => $this->tabQuery($user, $validator, $t)->count()]);

        return response()->json([
            'data' => DocumentResource::collection($documents->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'per_page' => $documents->perPage(),
                'total' => $documents->total(),
                'from' => $documents->firstItem(),
                'to' => $documents->lastItem(),
                'mode' => $validator ? 'validator' : 'depositor',
                'tab' => $tab,
                'counts' => $counts,
                'blocked' => $this->blockedFor($user),
            ],
        ]);
    }

    /**
     * Documents bloqués (07/12/2026) : en attente sans personne pour les valider. Signalés aux
     * administrateurs (users.manage), qui peuvent désigner un valideur ; seuls les documents qu'ils
     * peuvent consulter sont nommés, les autres sont seulement comptés.
     *
     * @return array{count: int, documents: list<array<string, mixed>>}|null
     */
    private function blockedFor(User $user): ?array
    {
        if (! $user->can(PermissionName::UsersManage->value)) {
            return null;
        }

        $blocked = $this->validation->blocked((int) $user->company_id);

        return [
            'count' => $blocked->count(),
            'documents' => $blocked
                ->filter(fn (Document $document) => Gate::forUser($user)->allows('view', $document))
                ->take(10)
                ->map(fn (Document $document) => [
                    'id' => $document->id,
                    'label' => $document->label,
                    'name' => $document->stored_name,
                    'depositor' => $document->depositor?->name,
                    'submitted_at' => $document->submitted_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /**
     * Pastille du menu : documents à traiter (valideur) ou dépôts à suivre (en attente, rejetés).
     */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isPlatformAccount()) {
            return response()->json(['count' => 0, 'mode' => null]);
        }

        if ($this->isValidator($user)) {
            $count = Document::query()->validatableBy($user)
                ->whereIn('status', [Document::STATUS_PENDING, Document::STATUS_REVIEW])
                ->where('depositor_id', '!=', $user->id)
                ->count();

            return response()->json(['count' => $count, 'mode' => 'validator']);
        }

        $count = $this->own($user)->whereIn('status', [Document::STATUS_PENDING, Document::STATUS_REJECTED, Document::STATUS_CORRECTION])->count();

        return response()->json(['count' => $count, 'mode' => 'depositor']);
    }

    /**
     * Historique des décisions d'un document.
     */
    public function decisions(Document $document): JsonResponse
    {
        Gate::authorize('view', $document);

        return response()->json([
            'data' => $document->decisions()->with('user:id,name')->get()->map(fn (DocumentDecision $d) => [
                'id' => $d->id,
                'action' => $d->action,
                'label' => DocumentDecision::LABELS[$d->action] ?? $d->action,
                'step' => $d->step,
                'step_label' => $d->step_label,
                'user' => $d->user?->name,
                'reason' => $d->reason,
                'version' => $d->version_number,
                'created_at' => $d->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function submit(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('submit', $document);

        return $this->respond($this->validation->submit($document, $request->user()), 'Document soumis à validation.');
    }

    public function take(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('validate', $document);

        return $this->respond($this->validation->takeInCharge($document, $request->user()), 'Document pris en charge : en cours de vérification.');
    }

    public function approve(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('validate', $document);

        return $this->respond($this->validation->approve($document, $request->user()), 'Document validé.');
    }

    public function reject(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('validate', $document);
        $data = $request->validate(
            ['reason' => ['required', 'string', 'min:'.DocumentValidationService::REASON_MIN, 'max:500']],
            [
                'reason.required' => 'Le motif du rejet est obligatoire.',
                'reason.min' => 'Le motif du rejet doit compter au moins '.DocumentValidationService::REASON_MIN.' caractères.',
            ],
        );

        return $this->respond($this->validation->reject($document, $request->user(), $data['reason']), "Document rejeté : le circuit s'arrête.");
    }

    /**
     * Demande de correction (série 2, point 4) : retour au déposant, motif obligatoire.
     */
    public function requestCorrection(Request $request, Document $document): JsonResponse
    {
        Gate::authorize('validate', $document);
        $data = $request->validate(
            ['reason' => ['required', 'string', 'min:'.DocumentValidationService::REASON_MIN, 'max:500']],
            [
                'reason.required' => 'Le motif de la demande de correction est obligatoire.',
                'reason.min' => 'Le motif de la demande de correction doit compter au moins '.DocumentValidationService::REASON_MIN.' caractères.',
            ],
        );

        return $this->respond($this->validation->requestCorrection($document, $request->user(), $data['reason']), 'Correction demandée : le document revient au déposant.');
    }

    private function respond(Document $document, string $message): JsonResponse
    {
        return response()->json([
            'data' => new DocumentResource($document->load(['client', 'type', 'depositor', 'validator', 'currentVersion'])),
            'message' => $message,
        ]);
    }

    /**
     * @return Builder<Document>
     */
    private function tabQuery(User $user, bool $validator, string $tab): Builder
    {
        if ($tab === 'brouillon') {
            return $this->own($user)->where('status', Document::STATUS_DRAFT);
        }

        if (! $validator) {
            $query = $this->own($user);
        } elseif (in_array($tab, ['attente', 'verification'], true)) {
            // À traiter : documents dont l'étape en cours revient au compte.
            $query = Document::query()->validatableBy($user);
        } else {
            // Historique : documents de son périmètre de validation, ou sur lesquels il a statué.
            $query = Document::query()->visibleTo($user)->where(fn (Builder $q) => $q
                ->whereIn('documents.id', Document::query()->validatableBy($user)->select('documents.id'))
                ->orWhereIn('documents.id', DocumentDecision::query()->where('user_id', $user->id)->select('document_id')));
        }

        return $tab === 'mes'
            ? $query->whereIn('status', [Document::STATUS_PENDING, Document::STATUS_REVIEW])
            : $query->where('status', $tab);
    }

    /**
     * @return Builder<Document>
     */
    private function own(User $user): Builder
    {
        return Document::query()->visibleTo($user)->where('depositor_id', $user->id);
    }

    private function isValidator(User $user): bool
    {
        return $user->checkPermissionTo(PermissionName::DocumentsValidate->value);
    }

    private function denyPlatform(User $user): void
    {
        if ($user->isPlatformAccount()) {
            throw new AccessDeniedHttpException('Le compte de la plateforme n\'accède pas au contenu documentaire.');
        }
    }
}
