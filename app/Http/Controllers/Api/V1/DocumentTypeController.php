<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organisation\StoreDocumentTypeRequest;
use App\Http\Requests\Organisation\UpdateDocumentTypeRequest;
use App\Http\Resources\DocumentTypeResource;
use App\Models\DocumentType;
use App\Policies\DocumentTypePolicy;
use App\Services\Organisation\DocumentNamingService;
use App\Services\Security\AuditLogger;
use App\Support\CodeGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Types documentaires (lot 3.1, Q-07).
 *
 * Gestion des types de documents et de leurs catégories.
 * Écriture réservée à settings.documentary (Responsable GED).
 */
class DocumentTypeController extends Controller
{
    public function __construct(
        private readonly DocumentTypePolicy $policy,
        private readonly DocumentNamingService $naming,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', DocumentType::class);

        $types = DocumentType::query()
            ->with('category')
            ->orderBy('code')
            ->get();

        return DocumentTypeResource::collection($types);
    }

    public function show(DocumentType $documentType): DocumentTypeResource
    {
        Gate::authorize('view', $documentType);

        return new DocumentTypeResource($documentType->load('category'));
    }

    public function store(StoreDocumentTypeRequest $request): JsonResponse
    {
        Gate::authorize('create', DocumentType::class);

        $data = $request->validated();
        $companyId = $request->user()->company_id;
        $data['code'] = filled($data['code'] ?? null)
            ? $data['code']
            : CodeGenerator::next($data['name'], fn (string $c) => DocumentType::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('code', $c)->exists());
        // Circuit choisi à la création (07/12/2026, série 2, point 4) : le type est soumis à validation.
        if (array_key_exists('validation_circuit_id', $data)) {
            $data['requires_validation'] = $data['validation_circuit_id'] !== null;
        }
        $space = str_starts_with($data['target'], 'cab/') ? 'cabinet' : 'client';
        $type = DocumentType::create($data + [
            'space' => $space,
            'requires_validation' => false,
            'cabinet_only' => false,
            'is_active' => true,
            'position' => (int) DocumentType::query()->max('position') + 1,
        ]);

        $this->audit->log(AuditEvent::DocumentTypeCreated, true, details: [
            'type' => $type->auditReference() + ['target' => $type->target, 'space' => $space],
        ], actor: $request->user());

        return (new DocumentTypeResource($type->load('category')))
            ->additional(['message' => 'Type documentaire créé.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateDocumentTypeRequest $request, DocumentType $documentType): DocumentTypeResource
    {
        Gate::authorize('update', $documentType);

        $before = $documentType->only(['name', 'requires_validation', 'validation_circuit_id', 'is_active']);
        $data = $request->validated();

        // Circuit (07/12/2026, série 2, point 4) : choisir un circuit soumet le type à validation ;
        // « aucun » l'en retire.
        if (array_key_exists('validation_circuit_id', $data)) {
            $data['requires_validation'] = $data['validation_circuit_id'] !== null;
        } elseif (($data['requires_validation'] ?? null) === false) {
            $data['validation_circuit_id'] = null;
        }

        $documentType->update($data);
        $changes = array_diff_assoc(
            array_map('strval', $documentType->only(array_keys($data))),
            array_map('strval', array_intersect_key($before, $data)),
        );

        if ($changes) {
            $this->audit->log(AuditEvent::DocumentTypeUpdated, true, details: [
                'type' => $documentType->auditReference(),
                'before' => array_intersect_key($before, $changes),
                'after' => $documentType->only(array_keys($changes)),
            ], actor: $request->user());
        }

        return new DocumentTypeResource($documentType->fresh('category'));
    }

    /**
     * Calcule un nom de fichier à partir des métadonnées (aperçu, sans stockage).
     * Utile pour le testeur de règle de nommage du responsable GED.
     */
    public function computeName(Request $request): JsonResponse
    {
        $data = $request->validate([
            'document_date' => ['required', 'date'],
            'client_code' => ['nullable', 'string', 'max:20'],
            'type_code' => ['required', 'string', 'max:10'],
            'tiers' => ['nullable', 'string', 'max:120'],
            'label' => ['required', 'string', 'max:160'],
            'extension' => ['nullable', 'string', 'max:10'],
        ]);

        // Décision X4 : AAAA-MM-JJ_CLIENT_TYPE_TIERS_LIBELLE.ext (CAB pour l'Espace Cabinet).
        $fileName = $this->naming->name(
            $data['document_date'],
            $data['client_code'] ?? DocumentNamingService::internalOwner((int) $request->user()->company_id),
            $data['type_code'],
            $data['tiers'] ?? null,
            $data['label'],
            $data['extension'] ?? 'pdf',
        );

        return response()->json(['file_name' => $fileName]);
    }
}
