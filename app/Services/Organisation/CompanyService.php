<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Services\Security\SessionInvalidator;
use App\Services\Security\UserAdministrationService;
use App\Support\CodeGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gestion des compagnies par le Super Administrateur de la plateforme (étape A, M1).
 *
 * À sa création, une compagnie reçoit son arborescence de référence (00_DIRECTION à 99_ARCHIVES)
 * et la liste type des référentiels documentaires. Une compagnie n'est jamais supprimée :
 * sa désactivation ferme les sessions de ses comptes et bloque leur connexion.
 */
class CompanyService
{
    /** Fiche d'identité (02/12/2026), modifiable aussi par l'Administrateur de la compagnie. */
    public const IDENTITY = ['name', 'short_name', 'legal_form', 'rccm', 'dfe', 'address', 'phone', 'email', 'signatory_name', 'signatory_title'];

    private const EDITABLE = [...self::IDENTITY, 'storage_quota_gb'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FolderService $folders,
        private readonly DocumentReferentialService $referential,
        private readonly UserAdministrationService $users,
        private readonly SessionInvalidator $sessions,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Company
    {
        $company = DB::transaction(function () use ($data, $actor) {
            $company = new Company([
                ...array_intersect_key($data, array_flip(self::EDITABLE)),
                'code' => $code = filled($data['code'] ?? null)
                    ? (string) $data['code']
                    : CodeGenerator::next((string) $data['name'], fn (string $c) => Company::query()->where('code', $c)->exists()),
                'slug' => Str::slug($code),
                'is_active' => true,
            ]);
            // Nature de l'organisation (02/12/2026) : fixée à la création, elle détermine le paramétrage.
            $type = OrganizationType::tryFrom((string) ($data['type'] ?? '')) ?? OrganizationType::Cabinet;
            $company->forceFill(['created_by' => $actor->id, 'type' => $type])->save();

            $this->folders->ensureReferenceTree($company->id);
            $this->referential->seedForCompany($company->id);

            // Départements (cabinet) ou services (entreprise) par défaut, modifiables ensuite ; pour
            // une entreprise, chacun reçoit son dossier dans l'Espace Entreprise.
            foreach ($type->defaultDepartments() as $default) {
                $department = new Department(['code' => $default['code'], 'name' => $default['name'], 'is_active' => true]);
                $department->forceFill(['company_id' => $company->id, 'created_by' => $actor->id])->save();
                $this->folders->ensureServiceFolder($department);
            }

            return $company;
        });

        $this->audit->log(AuditEvent::CompanyCreated, true, details: ['company' => $company->auditReference(), 'type' => $company->organizationType()->value], actor: $actor);

        return $company;
    }

    /**
     * Le code d'une compagnie est définitif (décision d) : seuls les autres champs changent.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Company $company, array $data, User $actor): Company
    {
        return $this->apply($company, array_intersect_key($data, array_flip(self::EDITABLE)), $actor);
    }

    /**
     * Fiche d'identité modifiée par l'Administrateur de la compagnie : ni code, ni type, ni quota.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateIdentity(Company $company, array $data, User $actor): Company
    {
        return $this->apply($company, array_intersect_key($data, array_flip(self::IDENTITY)), $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function apply(Company $company, array $data, User $actor): Company
    {
        $company->fill($data);
        $changes = array_keys($company->getDirty());
        $company->save();

        if ($changes !== []) {
            $this->audit->log(AuditEvent::CompanyUpdated, true, details: [
                'company' => $company->auditReference(),
                'fields' => $changes,
            ], actor: $actor, companyId: $company->id);
        }

        return $company;
    }

    public function deactivate(Company $company, User $actor): Company
    {
        $company->forceFill(['is_active' => false])->save();

        // Les comptes de la compagnie sont déconnectés immédiatement.
        $closed = User::query()->where('company_id', $company->id)->get()
            ->sum(fn (User $user) => $this->sessions->forUser($user));

        $this->audit->log(AuditEvent::CompanyDeactivated, true, details: [
            'company' => $company->auditReference(),
            'sessions_closed' => $closed,
        ], actor: $actor, companyId: $company->id);

        return $company;
    }

    public function activate(Company $company, User $actor): Company
    {
        $company->forceFill(['is_active' => true])->save();
        $this->audit->log(AuditEvent::CompanyActivated, true, details: ['company' => $company->auditReference()], actor: $actor, companyId: $company->id);

        return $company;
    }

    /**
     * Crée un Administrateur de compagnie : mot de passe généré ou défini par le Super Administrateur,
     * changement à la première connexion exigé ou non ; identifiants envoyés par e-mail au titulaire.
     *
     * @param  array{name: string, email: string, password?: string|null, must_change_password?: bool}  $data
     * @return array{0: User, 1: bool} le compte, et vrai si l'e-mail des identifiants est parti
     */
    public function createAdministrator(Company $company, array $data, User $actor): array
    {
        return $this->users->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => RoleName::CompanyAdmin->value,
            'company_id' => $company->id,
            'department_id' => null,
            'password' => $data['password'] ?? null,
            'must_change_password' => (bool) ($data['must_change_password'] ?? true),
        ], $actor);
    }
}
