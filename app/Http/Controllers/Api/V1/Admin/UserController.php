<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Services\Security\AccountInvitationService;
use App\Services\Security\LoginLockoutService;
use App\Services\Security\UserAdministrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Gestion des comptes par le Super Administrateur (permission users.manage).
 * Aucune inscription publique n'existe (règle H1) ; aucune suppression : on désactive.
 */
class UserController extends Controller
{
    public function __construct(
        private readonly UserAdministrationService $admin,
        private readonly LoginLockoutService $lockouts,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'company_id' => ['nullable', 'integer'],
        ]);

        $actor = $request->user();

        $users = User::query()
            ->with(['department', 'company', 'roles', 'creator:id,name'])
            // Étape A : un administrateur de compagnie ne voit que les comptes de sa compagnie ;
            // le Super Administrateur voit tous les comptes, avec un filtre facultatif par compagnie.
            ->when(
                ! $actor->isPlatformAccount(),
                fn ($q) => $q->where('company_id', $actor->company_id),
                fn ($q) => $q->when($filters['company_id'] ?? null, fn ($q, $id) => $q->where('company_id', $id)),
            )
            ->when($filters['search'] ?? null, function ($q, $search) {
                // « % » et « _ » saisis sont cherchés tels quels (échappement « ! », valable sous MySQL et SQLite).
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $q->where(fn ($q) => $q
                    ->whereRaw("name like ? escape '!'", [$pattern])
                    ->orWhereRaw("email like ? escape '!'", [$pattern]));
            })
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->role($role))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $lockedUntil = $this->lockouts->lockedUntilMany($users->pluck('email'));
        $users->through(fn (User $user) => new AdminUserResource($user, $lockedUntil[$user->email] ?? null));

        return AdminUserResource::collection($users);
    }

    public function show(User $user): AdminUserResource
    {
        return new AdminUserResource(
            $user->load(['department', 'creator:id,name']),
            $this->lockouts->lockedUntilMany([$user->email])[$user->email] ?? null,
        );
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        [$user, $sent] = $this->admin->create(
            [...$request->validated(), 'company_id' => $request->targetCompanyId()],
            $request->user(),
        );

        // Le mot de passe n'est jamais renvoyé : il part par e-mail au titulaire du compte (08/12/2026).
        return (new AdminUserResource($user))
            ->additional(self::credentialsOutcome($user, $sent, 'Compte créé.'))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): AdminUserResource
    {
        return new AdminUserResource($this->admin->update($user, $request->validated(), $request->user()));
    }

    public function deactivate(Request $request, User $user): AdminUserResource
    {
        return new AdminUserResource($this->admin->deactivate($user, $request->user()));
    }

    public function activate(Request $request, User $user): AdminUserResource
    {
        return new AdminUserResource($this->admin->activate($user, $request->user()));
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $sent = $this->admin->resetPassword($user, $request->user());

        return response()->json(self::credentialsOutcome($user, $sent, 'Nouveau mot de passe temporaire généré : l\'ancien ne fonctionne plus et les sessions de ce compte ont été fermées.'));
    }

    /**
     * Réponse après l'envoi des identifiants : jamais le mot de passe, seulement le résultat de l'envoi.
     *
     * Envoi juste après la réponse (08/12/2026) : credentials_sent vaut null et l'invitation est
     * « en attente » ; la liste des comptes affiche ensuite « envoyée » ou « non envoyée ».
     *
     * @return array{credentials_sent: bool|null, message: string}
     */
    public static function credentialsOutcome(User $user, ?bool $sent, string $done): array
    {
        $invitation = AdminUserResource::invitation($user);

        return [
            'credentials_sent' => $sent,
            'invitation' => $invitation,
            'message' => match ($sent) {
                null => $done.' L\'invitation est en cours d\'envoi à '.$user->email.' : son état s\'affiche sur le compte.',
                true => $done.' L\'invitation a été envoyée par e-mail à '.$user->email.'.',
                false => $done.' L\'invitation n\'a pas pu être envoyée : '.Str::lcfirst((string) ($invitation['error'] ?? AccountInvitationService::ERRORS['unknown']))
                    .' Corrigez le problème, puis utilisez « Renvoyer l\'invitation » sur ce compte.',
            },
        ];
    }

    public function unlock(Request $request, User $user): JsonResponse
    {
        $this->admin->unlock($user, $request->user());

        return response()->json(['message' => 'Le compte a été déverrouillé.']);
    }

    /**
     * Étape B (M4) : le compte principal transmet son statut, après confirmation de son mot de passe.
     */
    public function transferPrimary(Request $request, User $user): AdminUserResource
    {
        $data = $request->validate(
            ['current_password' => ['required', 'string']],
            ['current_password.required' => 'Saisissez votre mot de passe pour confirmer.'],
        );

        return (new AdminUserResource($this->admin->transferPrimary($request->user(), $user, $data['current_password'])))
            ->additional(['message' => 'Le statut de compte principal a été transmis.']);
    }
}
