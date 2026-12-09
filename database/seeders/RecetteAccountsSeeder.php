<?php

namespace Database\Seeders;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\AccessGrant;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use App\Services\Security\LoginLockoutService;
use App\Services\Security\PasswordService;
use Database\Seeders\Concerns\EnsuresTestOrganization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Comptes de recette : un compte par rôle, dans un cabinet (DC-KNOWING) et dans une entreprise de
 * test, plus le Super Administrateur de la plateforme (03/12/2026).
 *
 * - Environnements « local » et « testing » uniquement : refus explicite ailleurs.
 * - Mots de passe CONNUS, listés dans docs/recette/Acces-recette-GED.txt (fichier du poste, exclu de Git) :
 *   uniquement pour tester.
 * - Relançable : chaque exécution remet les comptes @recette.dc-knowing.com dans leur état initial
 *   (mot de passe, rôle, compte actif et déverrouillé, sessions fermées). Aucun autre compte n'est
 *   touché, sauf les anciens comptes @recette.test, renommés vers la nouvelle adresse (historique gardé).
 * - Données minimales pour que chaque rôle ait quelque chose à voir : un département (ou service)
 *   avec son responsable, un client suivi par ce département avec l'exercice en cours, et un accès
 *   nominatif pour le Stagiaire et l'Auditeur.
 *
 * Usage : php artisan db:seed --class=RecetteAccountsSeeder
 * Serveur de test en ligne : php artisan ged:recette-comptes (mêmes comptes, mots de passe aléatoires).
 */
class RecetteAccountsSeeder extends Seeder
{
    use EnsuresTestOrganization;

    public const DOMAIN = 'recette.dc-knowing.com';

    /** Domaine des premières versions (03/12/2026), remplacé à la demande : comptes renommés. */
    public const LEGACY_DOMAIN = 'recette.test';

    public const ENTERPRISE_CODE = 'RECENT';

    public const CLIENT_CODE = 'CLI-RECETTE';

    /**
     * Début de l'adresse, rôle, mot dans le mot de passe, ancien début d'adresse (@recette.test).
     * Adresse : {début}.{cabinet|entreprise}@recette.dc-knowing.com ; mot de passe :
     * Recette{Mot}{Cabinet|Entreprise}2026 (conforme à la politique : majuscule, minuscule, chiffre).
     */
    public const ROLES = [
        ['admin', RoleName::CompanyAdmin, 'Admin', 'admin'],
        ['directeur', RoleName::Director, 'Directeur', 'directeur'],
        ['responsable-ged', RoleName::GedManager, 'Ged', 'ged'],
        ['responsable-dept', RoleName::DepartmentManager, 'RespDept', 'resp-dept'],
        ['collaborateur', RoleName::Collaborator, 'Collab', 'collaborateur'],
        ['stagiaire', RoleName::Intern, 'Stagiaire', 'stagiaire'],
        ['auditeur', RoleName::Auditor, 'Auditeur', 'auditeur'],
    ];

    /** Organisation => [suffixe de l'adresse, mot du mot de passe, ancien suffixe]. */
    public const ORGANISATIONS = [
        'cabinet' => ['cabinet', 'Cabinet', 'cab'],
        'entreprise' => ['entreprise', 'Entreprise', 'ent'],
    ];

    public const PLATFORM = ['superadmin@recette.dc-knowing.com', 'RecetteSuperAdmin2026'];

    /**
     * Serveur de test en ligne (commande ged:recette-comptes) : mots de passe aléatoires, affichés une
     * seule fois par la commande, à la place des mots de passe connus du poste local.
     */
    public bool $randomPasswords = false;

    /** Lève le blocage hors local/testing : réservé à ged:recette-comptes (confirmation explicite). */
    public bool $allowAnyEnvironment = false;

    /** @var list<array{id: int, created: bool, organisation: string, type: string, role: string, email: string, password: string, perimetre: string}> */
    public array $accounts = [];

    public function run(PasswordService $passwords, LoginLockoutService $lockouts): void
    {
        if (! $this->allowAnyEnvironment && ! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Les comptes de recette ne peuvent être créés que dans les environnements « local » ou « testing ».');
        }

        $this->call(RolesAndPermissionsSeeder::class);

        DB::transaction(function () use ($passwords, $lockouts) {
            $this->account($passwords, $lockouts, null, null, RoleName::SuperAdmin, self::PLATFORM[0], self::PLATFORM[1], 'Plateforme', '—', 'Toute la plateforme (sans accès aux documents)', 'plateforme@'.self::LEGACY_DOMAIN);

            $cabinet = $this->ensureTestOrganization();
            $this->organisation($passwords, $lockouts, $cabinet, self::ORGANISATIONS['cabinet'], 'DC-KNOWING (Cabinet)');

            $enterprise = $this->ensureTestOrganization(self::ENTERPRISE_CODE, 'ENTREPRISE RECETTE', OrganizationType::Entreprise);
            $this->organisation($passwords, $lockouts, $enterprise, self::ORGANISATIONS['entreprise'], 'ENTREPRISE RECETTE (Entreprise)');
        });

        if (isset($this->command)) {
            $this->command->warn('Comptes de recette (local et testing uniquement) remis à zéro :');
            $this->command->table(['Organisation', 'Rôle', 'Adresse e-mail', 'Mot de passe'], array_map(
                fn (array $a) => [$a['organisation'], $a['role'], $a['email'], $a['password']],
                $this->accounts,
            ));
        }
    }

    /**
     * @param  array{0: string, 1: string, 2: string}  $naming
     */
    private function organisation(PasswordService $passwords, LoginLockoutService $lockouts, Company $company, array $naming, string $label): void
    {
        $enterprise = $company->organizationType() === OrganizationType::Entreprise;
        $department = Department::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $company->id, 'code' => 'REC'],
            ['name' => $enterprise ? 'Service recette' : 'Département recette', 'is_active' => true],
        );
        $department->forceFill(['is_active' => true])->save();
        if ($enterprise) {
            app(FolderService::class)->ensureServiceFolder($department);
        }

        $client = null;
        if (! $enterprise) {
            $client = Client::withoutGlobalScopes()->where('company_id', $company->id)->where('code', self::CLIENT_CODE)->first();
            if ($client === null) {
                $client = new Client(['code' => self::CLIENT_CODE, 'name' => 'CLIENT RECETTE SARL', 'is_active' => true]);
                $client->forceFill(['company_id' => $company->id])->save();
                app(FolderService::class)->createForClient($client);
            }
            $client->departments()->syncWithoutDetaching([$department->id]);
            app(ExerciseService::class)->open($client, (int) now()->year, null);
        }

        $unit = $enterprise ? 'Service recette' : 'Département recette';
        [$suffix, $orgWord, $legacySuffix] = $naming;

        foreach (self::ROLES as [$local, $role, $word, $legacyLocal]) {
            $inDepartment = in_array($role, [RoleName::DepartmentManager, RoleName::Collaborator, RoleName::Intern], true);
            $perimeter = match ($role->scope()) {
                'cabinet' => 'Toute l\'organisation',
                'departement' => $unit.($client ? ' (client '.self::CLIENT_CODE.')' : ''),
                default => $client ? 'Accès nominatif au client '.self::CLIENT_CODE : 'Accès nominatif au '.$unit,
            };

            $user = $this->account(
                $passwords, $lockouts, $company->id, $inDepartment ? $department->id : null, $role,
                "{$local}.{$suffix}@".self::DOMAIN, "Recette{$word}{$orgWord}2026", $label, $role->label(), $perimeter,
                "{$legacyLocal}.{$legacySuffix}@".self::LEGACY_DOMAIN,
            );

            if ($role === RoleName::DepartmentManager) {
                $department->forceFill(['manager_id' => $user->id])->save();
            }

            // Profils nominatifs : sans accès explicite, ils ne voient rien.
            if ($role->scope() === 'nominatif') {
                $grant = AccessGrant::withoutGlobalScopes()->firstOrNew([
                    'company_id' => $company->id,
                    'user_id' => $user->id,
                    'grantable_type' => $client ? AccessGrant::TYPE_CLIENT : AccessGrant::TYPE_DEPARTMENT,
                    'grantable_id' => $client?->id ?? $department->id,
                    'permission' => $role === RoleName::Intern ? AccessGrant::MODE_DEPOSIT : AccessGrant::MODE_READ,
                ]);
                $grant->forceFill(['mode' => $grant->permission, 'ends_on' => null])->save();
            }
        }
    }

    private function account(PasswordService $passwords, LoginLockoutService $lockouts, ?int $companyId, ?int $departmentId, RoleName $role, string $email, string $password, string $organisation, string $roleLabel, string $perimeter, string $legacyEmail): User
    {
        foreach ([$email, $legacyEmail] as $address) {
            $lockouts->clear($address);
            DB::table('password_reset_tokens')->where('email', $address)->delete();
        }

        // Ancien compte @recette.test : renommé plutôt que recréé (documents et journal conservés).
        $user = User::withoutGlobalScopes()->where('email', $email)->first()
            ?? User::withoutGlobalScopes()->where('email', $legacyEmail)->first()
            ?? new User;
        if ($this->randomPasswords) {
            $password = $passwords->generateTemporary();
        }
        $user->fill([
            'email' => $email,
            'name' => 'Recette · '.$role->label(),
            'password' => $password,
            'department_id' => $departmentId,
            'company_id' => $companyId,
            'is_active' => true,
        ]);
        $user->forceFill(['must_change_password' => false, 'password_changed_at' => now(), 'temporary_password_expires_at' => null])->save();
        $user->syncRoles([$role->value]);
        $passwords->recordCurrent($user);
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();

        $this->accounts[] = [
            'id' => $user->id,
            'created' => $user->wasRecentlyCreated,
            'organisation' => $organisation,
            'type' => $companyId === null ? 'Plateforme' : (str_contains($organisation, 'Entreprise') ? 'Entreprise' : 'Cabinet'),
            'role' => $role === RoleName::SuperAdmin ? $role->label() : $roleLabel,
            'email' => $email,
            'password' => $password,
            'perimetre' => $perimeter,
        ];

        return $user;
    }
}
