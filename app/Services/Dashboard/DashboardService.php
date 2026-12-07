<?php

namespace App\Services\Dashboard;

use App\Enums\PermissionName;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\Document;
use App\Models\Exercise;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\DocumentValidationService;
use App\Services\Security\LoginLockoutService;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Role;

/**
 * Tableau de bord (étape E, maquette « vDashboard ») : indicateurs réels, limités au périmètre du compte.
 *
 * - Compte de compagnie : clients et exercices visibles (portée du groupe), répartition des clients
 *   par département, activité récente (journal.view), alertes selon ses permissions.
 * - Compte de la plateforme : compagnies, comptes et groupes, sans aucun contenu documentaire.
 *
 * Indicateurs documentaires : documents visibles ; en attente et rejetés dans le périmètre de
 * validation (valideur) ou parmi ses propres dépôts (autres comptes).
 */
class DashboardService
{
    private const ACTIVITY_SIZE = 7;

    public function __construct(
        private readonly LoginLockoutService $lockouts,
        private readonly DocumentValidationService $validation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        return $user->isPlatformAccount() ? $this->platform($user) : $this->company($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function company(User $user): array
    {
        if (! $user->hasOrganizationModule('clients')) {
            return $this->enterprise($user);
        }

        $clients = Client::query()->visibleTo($user);
        $exercises = Exercise::query()->visibleTo($user);
        $year = (int) now()->year;

        $activeExercises = (clone $exercises)->where('statut', Exercise::STATUT_ACTIF)->count();
        $closedExercises = (clone $exercises)->where('statut', Exercise::STATUT_CLOTURE)->count();
        $activeClients = (clone $clients)->where('is_active', true)->count();
        // Validations : périmètre de validation pour un valideur, ses propres dépôts sinon.
        $validator = $user->checkPermissionTo(PermissionName::DocumentsValidate->value);
        $workflow = $validator
            ? Document::query()->validatableBy($user)
            : Document::query()->visibleTo($user)->where('depositor_id', $user->id);

        $kpis = [
            $this->kpi('clients', 'Clients suivis', $activeClients, 'building', '/clients'),
            $this->kpi('documents', 'Documents visibles', Document::query()->visibleTo($user)->count(), 'file-text', '/explorateur'),
            $this->kpi('pending', 'En attente de validation', (clone $workflow)->whereIn('status', [Document::STATUS_PENDING, Document::STATUS_REVIEW])->count(), 'clock', '/validations', $validator ? null : 'Vos dépôts'),
            $this->kpi('rejected', 'Documents rejetés', (clone $workflow)->where('status', Document::STATUS_REJECTED)->count(), 'circle-x', '/validations', $validator ? null : 'Vos dépôts', 'red'),
            $this->kpi('active_exercises', 'Exercices actifs', $activeExercises, 'layers', '/exercices', null, 'green'),
            $this->kpi('closed_exercises', 'Exercices à archiver', $closedExercises, 'archive', '/exercices'),
        ];

        $departments = $this->departmentsOf($user)
            ->withCount(['clients' => fn ($q) => $q->visibleTo($user)])
            ->orderBy('name')
            ->get()
            ->map(fn (Department $d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'clients' => (int) $d->clients_count])
            ->values()
            ->all();

        $alerts = [];

        if ($user->can(PermissionName::ExercisesCreate->value)) {
            $missing = (clone $clients)->where('is_active', true)
                ->whereDoesntHave('exercises', fn ($q) => $q->where('annee', $year))
                ->count();
            if ($missing > 0) {
                $alerts[] = $this->alert('gold', 'layers', "{$missing} client(s) actif(s) sans exercice {$year}.", '/exercices');
            }
        }

        if ($closedExercises > 0 && $user->can(PermissionName::ArchivesPropose->value)) {
            $alerts[] = $this->alert('gold', 'archive', "{$closedExercises} exercice(s) clôturé(s) éligible(s) à une proposition d'archivage.", '/exercices');
        }

        if ($user->can(PermissionName::UsersManage->value)) {
            $alerts = [...$alerts, ...$this->blockedAlerts($user), ...$this->accountAlerts(User::query()->where('company_id', $user->company_id))];
        }

        if ($user->roleScope() === 'nominatif') {
            $alerts[] = $this->alert('gold', 'shield', 'Votre profil ne voit que les dossiers qui vous sont ouverts nominativement.', null);
        }

        return [
            'scope' => 'company',
            'kpis' => $kpis,
            'departments' => $departments,
            'activity' => $this->activity($user),
            'alerts' => $alerts,
        ];
    }

    /**
     * Tableau de bord d'une entreprise (02/12/2026) : services, documents et contrats ; pas de
     * clients ni d'exercices.
     *
     * @return array<string, mixed>
     */
    private function enterprise(User $user): array
    {
        $validator = $user->checkPermissionTo(PermissionName::DocumentsValidate->value);
        $workflow = $validator
            ? Document::query()->validatableBy($user)
            : Document::query()->visibleTo($user)->where('depositor_id', $user->id);
        $visible = Document::query()->visibleTo($user);
        $contracts = (clone $visible)->whereHas('type', fn ($t) => $t->whereIn('code', ['CONTRAT', 'AVENANT', 'CONV']))->count();

        $services = $this->departmentsOf($user)->orderBy('name')->get();
        $folderService = Folder::query()->whereNotNull('department_id')->pluck('department_id', 'id');
        $perService = (clone $visible)->whereIn('folder_id', $folderService->keys())->selectRaw('folder_id, count(*) as total')->groupBy('folder_id')->pluck('total', 'folder_id')
            ->reduce(function (array $carry, $total, $folderId) use ($folderService) {
                $service = (int) $folderService[$folderId];
                $carry[$service] = ($carry[$service] ?? 0) + (int) $total;

                return $carry;
            }, []);

        $kpis = array_values(array_filter([
            // Nombre de services : utile à qui pilote toute l'organisation, pas à un profil de service (04/12/2026).
            $user->hasCompanyWideScope() ? $this->kpi('services', 'Services actifs', $services->count(), 'briefcase', '/departements') : null,
            $this->kpi('documents', 'Documents visibles', (clone $visible)->count(), 'file-text', '/explorateur'),
            $this->kpi('pending', 'En attente de validation', (clone $workflow)->whereIn('status', [Document::STATUS_PENDING, Document::STATUS_REVIEW])->count(), 'clock', '/validations', $validator ? null : 'Vos dépôts'),
            $this->kpi('rejected', 'Documents rejetés', (clone $workflow)->where('status', Document::STATUS_REJECTED)->count(), 'circle-x', '/validations', $validator ? null : 'Vos dépôts', 'red'),
            $this->kpi('month', 'Déposés ce mois-ci', (clone $visible)->where('created_at', '>=', now()->startOfMonth())->count(), 'upload', '/explorateur', null, 'green'),
            $this->kpi('contracts', 'Contrats', $contracts, 'file-signature', '/explorateur'),
        ]));

        $alerts = [];

        if ($user->can(PermissionName::UsersManage->value)) {
            $alerts = [...$alerts, ...$this->blockedAlerts($user), ...$this->accountAlerts(User::query()->where('company_id', $user->company_id))];
        }

        if ($user->roleScope() === 'nominatif') {
            $alerts[] = $this->alert('gold', 'shield', 'Votre profil ne voit que les dossiers qui vous sont ouverts nominativement.', null);
        }

        return [
            'scope' => 'company',
            'organization_type' => 'entreprise',
            'kpis' => $kpis,
            'departments' => $services->map(fn (Department $d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'documents' => (int) ($perService[$d->id] ?? 0)])->values()->all(),
            'activity' => $this->activity($user),
            'alerts' => $alerts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function platform(User $user): array
    {
        $companies = Company::query();
        $activeCompanies = (clone $companies)->where('is_active', true)->count();
        $inactiveCompanies = (clone $companies)->where('is_active', false)->count();
        $accounts = User::query()->whereNotNull('company_id');

        $kpis = [
            $this->kpi('companies', 'Compagnies actives', $activeCompanies, 'building', '/administration/compagnies'),
            $this->kpi('inactive_companies', 'Compagnies désactivées', $inactiveCompanies, 'circle-x', '/administration/compagnies', null, 'red'),
            $this->kpi('accounts', 'Comptes actifs', (clone $accounts)->where('is_active', true)->count(), 'users', '/administration/utilisateurs'),
            $this->kpi('locked_accounts', 'Comptes verrouillés', $this->lockedCount(clone $accounts), 'lock', '/administration/utilisateurs', null, 'red'),
            $this->kpi('groups', "Groupes d'accès", Role::query()->where('guard_name', 'web')->count(), 'key', '/administration/utilisateurs', null, 'green'),
            $this->kpi('administrators', 'Administrateurs de compagnie', User::role('admin_compagnie')->where('is_active', true)->count(), 'shield', '/administration/utilisateurs'),
        ];

        $alerts = [];

        // Compagnie active sans administrateur actif : personne ne peut gérer ses comptes.
        $orphans = Company::query()->where('is_active', true)
            ->whereNotIn('id', User::role('admin_compagnie')->where('is_active', true)->whereNotNull('company_id')->select('company_id'))
            ->orderBy('name')
            ->pluck('name');
        foreach ($orphans as $name) {
            $alerts[] = $this->alert('red', 'user', "La compagnie {$name} n'a aucun administrateur actif.", '/administration/compagnies');
        }

        if ($inactiveCompanies > 0) {
            $alerts[] = $this->alert('gold', 'building', "{$inactiveCompanies} compagnie(s) désactivée(s) : leurs comptes ne peuvent pas se connecter.", '/administration/compagnies');
        }

        $alerts = [...$alerts, ...$this->accountAlerts(User::query())];

        // Répartition des comptes actifs par compagnie (à la place des départements).
        $departments = Company::query()->where('is_active', true)->orderBy('name')->get()
            ->map(fn (Company $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'clients' => User::query()->where('company_id', $c->id)->where('is_active', true)->count(),
            ])->all();

        return [
            'scope' => 'platform',
            'kpis' => $kpis,
            'departments' => $departments,
            'activity' => $this->activity($user),
            'alerts' => $alerts,
        ];
    }

    /**
     * @param  Builder<User>  $users
     * @return list<array<string, mixed>>
     */
    private function accountAlerts($users): array
    {
        $alerts = [];
        $inactive = (clone $users)->where('is_active', false)->count();
        $locked = $this->lockedCount(clone $users);

        if ($locked > 0) {
            $alerts[] = $this->alert('red', 'lock', "{$locked} compte(s) verrouillé(s) après des échecs de connexion.", '/administration/utilisateurs');
        }
        if ($inactive > 0) {
            $alerts[] = $this->alert('gold', 'user', "{$inactive} compte(s) désactivé(s) : vérifiez les accès.", '/administration/utilisateurs');
        }

        return $alerts;
    }

    /**
     * Comptes verrouillés : table login_lockouts, indexée par l'empreinte de l'adresse e-mail.
     *
     * @param  Builder<User>  $users
     */
    private function lockedCount($users): int
    {
        return count($this->lockouts->lockedUntilMany($users->pluck('email')));
    }

    /**
     * Dernières entrées du journal, pour un compte autorisé à le lire (journal.view).
     *
     * @return list<array<string, mixed>>|null
     */
    private function activity(User $user): ?array
    {
        if (! $user->can(PermissionName::JournalView->value)) {
            return null;
        }

        return AuditLog::query()
            ->with(['user:id,name', 'actor:id,name'])
            ->when(! $user->isPlatformAccount(), fn ($q) => $q->where('company_id', $user->company_id))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_SIZE)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'occurred_at' => $log->occurred_at->toIso8601String(),
                'event' => $log->event->value,
                'label' => $log->event->label(),
                'success' => $log->result === 'success',
                'who' => $log->actor?->name ?? $log->user?->name ?? $log->email ?? 'Système',
                'target' => $log->actor && $log->user && $log->actor->id !== $log->user->id ? $log->user->name : null,
            ])
            ->all();
    }

    /**
     * Documents en attente que personne ne peut valider (07/12/2026) : l'administrateur doit
     * désigner un valideur.
     *
     * @return list<array<string, mixed>>
     */
    private function blockedAlerts(User $user): array
    {
        $blocked = $this->validation->blocked((int) $user->company_id)->count();

        return $blocked > 0
            ? [$this->alert('red', 'clock', "{$blocked} document(s) en attente que personne ne peut valider : désignez un valideur.", '/validations')]
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function kpi(string $key, string $label, ?int $value, string $icon, ?string $link, ?string $hint = null, ?string $tone = null): array
    {
        return compact('key', 'label', 'value', 'icon', 'link', 'hint', 'tone');
    }

    /**
     * @return array<string, mixed>
     */
    private function alert(string $tone, string $icon, string $message, ?string $link): array
    {
        return compact('tone', 'icon', 'message', 'link');
    }

    /**
     * Départements (ou services) actifs montrés au compte (04/12/2026) : tous pour un profil qui voit
     * toute l'organisation ; sinon seulement le sien. Les noms des autres services ne sont plus listés.
     *
     * @return Builder<Department>
     */
    private function departmentsOf(User $user): Builder
    {
        $query = Department::query()->where('is_active', true);

        return $user->hasCompanyWideScope() ? $query : $query->whereKey($user->department_id ?? 0);
    }
}
