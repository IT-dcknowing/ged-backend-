<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\ValidationCircuit;
use App\Models\ValidationCircuitStep;
use App\Services\Security\AuditLogger;
use App\Services\Security\CompanyRoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Circuits de validation réutilisables (07/12/2026, série 2, point 4), réglés dans les Paramètres
 * (settings.documentary). Les documents déjà soumis gardent la copie du circuit prise à la soumission.
 */
class ValidationCircuitService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CompanyRoleService $roles,
    ) {}

    /**
     * Rôles proposés pour une étape « un rôle » : ceux qui valident (documents.validate) dans
     * l'organisation, droits propres à l'organisation compris.
     *
     * @return list<array{name: string, label: string}>
     */
    public function approverRoles(int $companyId): array
    {
        return Role::query()->with('permissions')->get()
            ->reject(fn (Role $role) => $role->name === RoleName::SuperAdmin->value)
            ->filter(fn (Role $role) => in_array(
                PermissionName::DocumentsValidate->value,
                $this->roles->override($companyId, $role) ?? $role->permissions->pluck('name')->all(),
                true,
            ))
            ->map(fn (Role $role) => ['name' => $role->name, 'label' => RoleName::tryFrom($role->name)?->label() ?? $role->name])
            ->sortBy('label')->values()->all();
    }

    /**
     * @param  array{name: string, steps: list<array<string, mixed>>}  $data
     */
    public function save(?ValidationCircuit $circuit, array $data, User $actor): ValidationCircuit
    {
        $companyId = (int) $actor->company_id;
        $data = $this->validated($data, $companyId, $circuit);

        $circuit = DB::transaction(function () use ($circuit, $data, $actor, $companyId) {
            $circuit ??= new ValidationCircuit(['company_id' => $companyId, 'created_by' => $actor->id]);
            $circuit->fill(['name' => $data['name']])->save();
            $circuit->steps()->delete();

            foreach (array_values($data['steps']) as $i => $step) {
                $circuit->steps()->create([
                    'position' => $i + 1,
                    'label' => trim($step['label']),
                    'approver_type' => $step['type'],
                    'approver_role' => $step['type'] === ValidationCircuitStep::ROLE ? $step['role'] : null,
                ]);
            }

            return $circuit->load('steps');
        });

        $this->audit->log(AuditEvent::ValidationCircuitSaved, true, details: [
            'circuit' => ['id' => $circuit->id, 'name' => $circuit->name],
            'steps' => $circuit->steps->map(fn (ValidationCircuitStep $s) => $s->position.'. '.$s->label)->all(),
        ], actor: $actor);

        return $circuit;
    }

    public function delete(ValidationCircuit $circuit, User $actor): void
    {
        if ($circuit->is_default) {
            throw ValidationException::withMessages(['circuit' => 'Le circuit par défaut ne peut pas être supprimé.']);
        }

        $types = DocumentType::query()->where('validation_circuit_id', $circuit->id)->count();

        if ($types > 0) {
            throw ValidationException::withMessages(['circuit' => "Ce circuit est utilisé par {$types} type(s) de document : choisissez-leur un autre circuit avant de le supprimer."]);
        }

        $circuit->delete();

        $this->audit->log(AuditEvent::ValidationCircuitDeleted, true, details: [
            'circuit' => ['id' => $circuit->id, 'name' => $circuit->name],
        ], actor: $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, steps: list<array{label: string, type: string, role: string|null}>}
     */
    private function validated(array $data, int $companyId, ?ValidationCircuit $circuit): array
    {
        $roles = array_column($this->approverRoles($companyId), 'name');

        return validator($data, [
            'name' => ['required', 'string', 'min:3', 'max:80',
                Rule::unique('validation_circuits', 'name')->where('company_id', $companyId)->ignore($circuit?->id)],
            'steps' => ['required', 'array', 'min:1', 'max:'.ValidationCircuit::MAX_STEPS],
            'steps.*.label' => ['required', 'string', 'min:2', 'max:80'],
            'steps.*.type' => ['required', Rule::in(ValidationCircuitStep::TYPES)],
            'steps.*.role' => ['nullable', 'required_if:steps.*.type,'.ValidationCircuitStep::ROLE, Rule::in($roles)],
        ], [
            'name.unique' => 'Un circuit porte déjà ce nom.',
            'steps.required' => 'Un circuit compte au moins une étape.',
            'steps.min' => 'Un circuit compte au moins une étape.',
            'steps.max' => 'Un circuit compte au plus '.ValidationCircuit::MAX_STEPS.' étapes.',
            'steps.*.label.required' => 'Chaque étape a un libellé.',
            'steps.*.type.in' => 'Valideur inconnu.',
            'steps.*.role.required_if' => 'Choisissez le rôle qui valide cette étape.',
            'steps.*.role.in' => 'Ce rôle ne valide pas de documents dans l\'organisation.',
        ])->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(ValidationCircuit $circuit, int $types = 0): array
    {
        return [
            'id' => $circuit->id,
            'name' => $circuit->name,
            'is_default' => $circuit->is_default,
            'types' => $types,
            'steps' => $circuit->steps->map(fn (ValidationCircuitStep $s) => [
                'label' => $s->label,
                'type' => $s->approver_type,
                'role' => $s->approver_role,
                'role_label' => $s->approver_role !== null ? (RoleName::tryFrom($s->approver_role)?->label() ?? $s->approver_role) : null,
                'type_label' => ValidationCircuitStep::TYPE_LABELS[$s->approver_type] ?? $s->approver_type,
            ])->values()->all(),
        ];
    }
}
