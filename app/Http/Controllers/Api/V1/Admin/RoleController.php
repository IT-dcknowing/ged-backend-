<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\Security\AdminAuthority;
use App\Services\Security\CompanyRoleService;
use App\Services\Security\LoginLockoutService;
use App\Services\Security\PasswordService;
use App\Services\Security\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

/**
 * Groupes d'utilisateurs, habilitations et règles de connexion (étape D, décision M3).
 *
 * Consultation : users.manage. Création et modification des groupes : roles.manage (Super
 * Administrateur). Habilitations supplémentaires d'un compte : habilitations.manage.
 */
class RoleController extends Controller
{
    public function __construct(
        private readonly RoleService $roles,
        private readonly CompanyRoleService $companyRoles,
    ) {}

    /**
     * Groupes visibles par le compte, avec leurs permissions classées par module et leur nombre de membres.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();

        $records = Role::query()->where('guard_name', 'web')->with('permissions:id,name')->get()
            ->reject(fn (Role $role) => ! $actor->isPlatformAccount() && RoleName::tryFrom($role->name)?->isPlatformRole())
            ->sortBy(fn (Role $role) => [
                $role->is_system ? 0 : 1,
                ($system = RoleName::tryFrom($role->name)) ? array_search($system, RoleName::cases(), true) : 0,
                mb_strtolower($role->label ?? $role->name),
            ])
            ->values();

        // Nombre de comptes par groupe ; limité à sa compagnie pour un administrateur de compagnie.
        $counts = DB::table(config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->when(! $actor->isPlatformAccount(), fn ($q) => $q
                ->join('users', 'users.id', '=', 'model_id')
                ->where('users.company_id', $actor->company_id))
            ->selectRaw('role_id, count(*) as total')
            ->groupBy('role_id')
            ->pluck('total', 'role_id');

        // Droits propres à l'organisation du compte (02/12/2026) : ceux adaptés par son Administrateur.
        $companyId = $actor->isPlatformAccount() ? null : (int) $actor->company_id;

        return response()->json([
            'data' => $records->map(fn (Role $role) => $this->present($role, (int) ($counts[$role->id] ?? 0), $companyId))->all(),
            'meta' => [
                'permissions' => array_map(fn (PermissionName $p) => $this->permission($p), PermissionName::cases()),
                'modules' => PermissionName::modules(),
                'scopes' => collect(RoleService::SCOPES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'can_manage' => $actor->can(PermissionName::RolesManage->value),
                // L'Administrateur d'une organisation adapte les droits des groupes pour elle seule.
                'can_customize' => $companyId !== null && $actor->can(PermissionName::HabilitationsManage->value),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // 02/12/2026 : généré à partir de la description (ex. ASS-01) s'il n'est pas fourni.
            'key' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{2,40}$/', Rule::unique('roles', 'name')],
            'label' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'scope' => ['required', Rule::in(array_keys(RoleService::SCOPES))],
            'permissions' => ['array'],
            'permissions.*' => ['string'],
        ], $this->messages());

        $role = $this->roles->create($data, $request->user());

        return response()->json(['data' => $this->present($role->load('permissions'), 0), 'message' => 'Groupe créé.'], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate([
            'key' => ['prohibited'],
            'label' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'scope' => ['sometimes', 'required', Rule::in(array_keys(RoleService::SCOPES))],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string'],
        ], $this->messages());

        $role = $this->roles->update($role, $data, $request->user());

        return response()->json(['data' => $this->present($role, $role->users()->count()), 'message' => 'Groupe enregistré.']);
    }

    /**
     * Suppression d'un groupe créé sur la plateforme ; refusée pour un rôle système. Ses membres sont
     * déplacés dans le groupe de remplacement (`replacement`, obligatoire s'il y en a).
     */
    public function destroy(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate(['replacement' => ['nullable', 'string', 'max:125']]);
        $this->roles->delete($role, $request->user(), $data['replacement'] ?? null);

        return response()->json(['message' => 'Groupe supprimé.']);
    }

    /**
     * Droits du groupe adaptés pour l'organisation du compte (habilitations.manage, 02/12/2026).
     */
    public function customize(Request $request, Role $role): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor->company === null || RoleName::tryFrom($role->name)?->isPlatformRole(), 404);
        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string']]);
        // Audit de sécurité (09/12/2026) : un compte délégué n'ajoute à un groupe que des droits qu'il détient.
        $current = $this->companyRoles->override((int) $actor->company_id, $role) ?? $role->permissions->pluck('name')->all();
        app(AdminAuthority::class)->ensureCanGrant($actor, array_values(array_diff($data['permissions'], $current)));

        $this->companyRoles->customize($actor->company, $role, $data['permissions'], $actor);

        return response()->json([
            'data' => $this->present($role, $this->membersInCompany($role, (int) $actor->company_id), (int) $actor->company_id),
            'message' => 'Droits du groupe enregistrés pour votre organisation.',
        ]);
    }

    /**
     * Le groupe reprend, dans l'organisation du compte, les droits du catalogue commun.
     */
    public function resetCustomization(Request $request, Role $role): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor->company === null || RoleName::tryFrom($role->name)?->isPlatformRole(), 404);

        $this->companyRoles->reset($actor->company, $role, $actor);

        return response()->json([
            'data' => $this->present($role, $this->membersInCompany($role, (int) $actor->company_id), (int) $actor->company_id),
            'message' => 'Droits par défaut rétablis pour votre organisation.',
        ]);
    }

    private function membersInCompany(Role $role, int $companyId): int
    {
        return User::role($role->name)->where('company_id', $companyId)->count();
    }

    /**
     * Membres d'un groupe ; un administrateur de compagnie ne voit que ceux de sa compagnie.
     */
    public function members(Request $request, Role $role): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor->isPlatformAccount() && RoleName::tryFrom($role->name)?->isPlatformRole(), 404);

        $members = User::role($role->name)
            ->with(['department', 'company'])
            ->when(! $actor->isPlatformAccount(), fn ($q) => $q->where('company_id', $actor->company_id))
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_active' => (bool) $user->is_active,
                'department' => $user->department?->name,
                'company' => $user->company?->name,
            ]);

        return response()->json(['data' => $members]);
    }

    /**
     * Habilitations supplémentaires d'un compte (permissions en plus de son groupe).
     */
    public function updateUserPermissions(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string']]);
        $user = $this->roles->syncUserPermissions($user, $data['permissions'], $request->user());

        return response()->json([
            'data' => ['extra_permissions' => $user->getDirectPermissions()->pluck('name')->sort()->values()],
            'message' => 'Habilitations enregistrées.',
        ]);
    }

    /**
     * Règles de connexion en vigueur (consultation seule, décision M5).
     */
    public function loginRules(): JsonResponse
    {
        return response()->json(['data' => [
            ['key' => 'password_length', 'label' => 'Longueur du mot de passe', 'value' => StrongPassword::MIN_LENGTH.' à '.StrongPassword::MAX_LENGTH.' caractères'],
            ['key' => 'password_complexity', 'label' => 'Composition', 'value' => 'Au moins une majuscule, une minuscule et un chiffre'],
            ['key' => 'password_history', 'label' => 'Réutilisation', 'value' => 'Refus du mot de passe actuel et des '.(PasswordService::HISTORY_DEPTH - 1).' précédents'],
            ['key' => 'first_login', 'label' => 'Première connexion', 'value' => 'Changement obligatoire du mot de passe temporaire'],
            ['key' => 'lockout', 'label' => 'Verrouillage', 'value' => LoginLockoutService::MAX_ATTEMPTS.' échecs consécutifs depuis un même poste ('.LoginLockoutService::GLOBAL_MAX_ATTEMPTS.' tous postes confondus) : connexion bloquée '.LoginLockoutService::LOCK_MINUTES.' minutes'],
            ['key' => 'session', 'label' => 'Session', 'value' => 'Fermée après '.config('session.lifetime').' minutes d\'inactivité'],
            ['key' => 'reset', 'label' => 'Mot de passe oublié', 'value' => 'Lien par e-mail, valable une heure, utilisable une seule fois'],
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Role $role, int $usersCount, ?int $companyId = null): array
    {
        $system = RoleName::tryFrom($role->name);
        $override = $companyId !== null ? $this->companyRoles->override($companyId, $role) : null;
        $names = $override !== null ? collect($override) : $role->permissions->pluck('name');

        return [
            'id' => $role->id,
            'key' => $role->name,
            'label' => $role->label ?? $system?->label() ?? $role->name,
            'description' => $role->description ?? $system?->description() ?? '',
            'is_system' => (bool) $role->is_system,
            'scope' => $role->scope ?? $system?->scope() ?? 'nominatif',
            'locked' => (bool) $system?->hasLockedPermissions(),
            'users_count' => $usersCount,
            // Droits adaptés par l'organisation du compte (02/12/2026) ; faux : ceux du catalogue commun.
            'customized' => $override !== null,
            'permissions' => $names->sort()->values()
                ->map(fn (string $name) => ($p = PermissionName::tryFrom($name)) ? $this->permission($p) : ['key' => $name, 'label' => $name, 'module' => 'Autres', 'platform_only' => false])
                ->all(),
        ];
    }

    /**
     * @return array{key: string, label: string, module: string, platform_only: bool}
     */
    private function permission(PermissionName $p): array
    {
        return ['key' => $p->value, 'label' => $p->label(), 'module' => $p->module(), 'platform_only' => $p->isPlatformOnly()];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'key.required' => 'Saisissez le code du groupe.',
            'key.regex' => 'Le code contient 3 à 41 caractères : lettres minuscules, chiffres et « _ », en commençant par une lettre.',
            'key.unique' => 'Un groupe utilise déjà ce code.',
            'key.prohibited' => 'Le code d\'un groupe ne se modifie pas.',
            'label.required' => 'Saisissez la description courte du groupe.',
            'scope.required' => 'Choisissez la portée du groupe.',
            'scope.in' => 'Cette portée n\'existe pas.',
        ];
    }
}
