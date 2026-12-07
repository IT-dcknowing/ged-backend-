<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DocumentType;
use App\Models\ValidationCircuit;
use App\Models\ValidationCircuitStep;
use App\Services\Organisation\ValidationCircuitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paramètres > Circuits de validation (07/12/2026, série 2, point 4) : settings.documentary.
 */
class ValidationCircuitController extends Controller
{
    public function __construct(private readonly ValidationCircuitService $circuits) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $request->user()->company_id;
        ValidationCircuit::defaultFor($companyId);
        $usage = DocumentType::query()->whereNotNull('validation_circuit_id')
            ->selectRaw('validation_circuit_id, count(*) as total')->groupBy('validation_circuit_id')
            ->pluck('total', 'validation_circuit_id');

        return response()->json([
            'data' => ValidationCircuit::query()->with('steps')->orderByDesc('is_default')->orderBy('name')->get()
                ->map(fn (ValidationCircuit $c) => ValidationCircuitService::present($c, (int) ($usage[$c->id] ?? 0)))->all(),
            'approver_types' => collect(ValidationCircuitStep::TYPES)
                ->map(fn (string $t) => ['value' => $t, 'label' => ValidationCircuitStep::TYPE_LABELS[$t]])->all(),
            'roles' => $this->circuits->approverRoles($companyId),
            'max_steps' => ValidationCircuit::MAX_STEPS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $circuit = $this->circuits->save(null, $request->only(['name', 'steps']), $request->user());

        return response()->json([
            'data' => ValidationCircuitService::present($circuit),
            'message' => 'Circuit de validation créé.',
        ], 201);
    }

    public function update(Request $request, ValidationCircuit $circuit): JsonResponse
    {
        $circuit = $this->circuits->save($circuit, $request->only(['name', 'steps']), $request->user());
        $types = DocumentType::query()->where('validation_circuit_id', $circuit->id)->count();

        return response()->json([
            'data' => ValidationCircuitService::present($circuit, $types),
            'message' => 'Circuit enregistré : il s\'applique aux prochaines soumissions.',
        ]);
    }

    public function destroy(Request $request, ValidationCircuit $circuit): JsonResponse
    {
        $this->circuits->delete($circuit, $request->user());

        return response()->json(['message' => 'Circuit supprimé.']);
    }
}
