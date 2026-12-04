<?php

namespace App\Enums;

use App\Enums\PermissionName as P;

/**
 * Les sept profils du cahier des charges (section 6).
 *
 * La matrice des permissions est PROVISOIRE : elle reprend la maquette v1.1 et reste
 * à confirmer par DC-KNOWING (cahier des charges, section 15). Après modification,
 * relancer : php artisan db:seed --class=RolesAndPermissionsSeeder
 */
enum RoleName: string
{
    case SuperAdmin = 'super_admin';
    case CompanyAdmin = 'admin_compagnie';
    case Director = 'directeur';
    case GedManager = 'resp_ged';
    case DepartmentManager = 'resp_dept';
    case Collaborator = 'collaborateur';
    case Intern = 'stagiaire';
    case Auditor = 'auditeur';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Administrateur',
            self::CompanyAdmin => 'Administrateur de compagnie',
            self::Director => 'Directeur du Cabinet',
            self::GedManager => 'Responsable GED',
            self::DepartmentManager => 'Responsable de Département',
            self::Collaborator => 'Collaborateur',
            self::Intern => 'Stagiaire',
            self::Auditor => 'Auditeur / Lecteur',
        };
    }

    /**
     * Responsabilités du rôle, reprises du cahier des charges (section 6).
     */
    public function description(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Administration de la plateforme : compagnies, administrateurs des compagnies et supervision technique, sans accès au contenu documentaire.',
            self::CompanyAdmin => 'Paramétrage de sa compagnie : comptes, départements, clients, référentiels et droits, dans la limite de sa compagnie.',
            self::Director => 'Vision transversale, supervision des départements et clients, consultation des indicateurs et arbitrages.',
            self::GedManager => 'Organisation documentaire, contrôle du classement, suivi des anomalies et administration des archives.',
            self::DepartmentManager => 'Gestion des collaborateurs de son département, suivi des clients affectés et validation des documents de son périmètre.',
            self::Collaborator => 'Dépôt, consultation et modification des documents autorisés dans les espaces qui lui sont affectés.',
            self::Intern => 'Accès limité aux dossiers et actions explicitement autorisés ; pas de validation ni d\'administration par défaut.',
            self::Auditor => 'Consultation seule des espaces et documents explicitement ouverts à son profil.',
        };
    }

    /**
     * Rôles qui voient tout le cabinet sans restriction de département.
     */
    public function hasCabinetWideScope(): bool
    {
        return in_array($this, [self::SuperAdmin, self::CompanyAdmin, self::Director, self::GedManager], true);
    }

    /**
     * Rôle de niveau plateforme : le compte n'appartient à aucune compagnie (M1).
     */
    public function isPlatformRole(): bool
    {
        return $this === self::SuperAdmin;
    }

    /**
     * Rôles qui administrent une compagnie (comptes, départements, clients) : l'Administrateur de compagnie.
     */
    public function administersCompany(): bool
    {
        return $this === self::CompanyAdmin;
    }

    /**
     * Portée du rôle (étape D) : cabinet = toute sa compagnie, departement = son département,
     * nominatif = uniquement les accès qui lui sont explicitement ouverts.
     */
    public function scope(): string
    {
        return match ($this) {
            self::SuperAdmin, self::CompanyAdmin, self::Director, self::GedManager => 'cabinet',
            self::DepartmentManager, self::Collaborator => 'departement',
            self::Intern, self::Auditor => 'nominatif',
        };
    }

    /**
     * Droits verrouillés : le rôle reçoit toujours ses permissions du code et ne se modifie pas
     * depuis l'interface (protection du Super Administrateur, M4).
     */
    public function hasLockedPermissions(): bool
    {
        return in_array($this, [self::SuperAdmin, self::CompanyAdmin], true);
    }

    /**
     * @return list<P>
     */
    public function permissions(): array
    {
        return match ($this) {
            // Administration de la plateforme uniquement (04/12/2026) : organisations, comptes, groupes,
            // habilitations et journal. Ni documents, ni départements, ni clients, ni exercices annuels.
            self::SuperAdmin => [
                P::CompaniesManage, P::UsersManage, P::RolesManage, P::HabilitationsManage, P::JournalView,
            ],
            // Toutes les permissions, sauf celles de la plateforme et l'accès au contenu des espaces
            // restreints (le Super Administrateur n'y accédait pas par défaut, matrice du 25/11).
            self::CompanyAdmin => array_values(array_filter(
                P::cases(),
                fn (P $p) => ! $p->isPlatformOnly() && ! in_array($p, [P::SpaceDirection, P::SpaceHr, P::SpaceArchives, P::SpaceKyc], true),
            )),
            self::Director => [
                P::DocumentsValidate, P::DocumentsDownload,
                P::ExercisesClose,
                P::ArchivesConfirm, P::ArchivesReopen,
                P::JournalView,
                P::SpaceDirection, P::SpaceHr, P::SpaceKyc,
            ],
            self::GedManager => [
                P::DocumentsUpload, P::DocumentsEdit, P::DocumentsDelete, P::DocumentsSubmit, P::DocumentsDownload,
                P::FoldersCreate, P::ClientsManage,
                P::ExercisesCreate, P::ExercisesClose,
                P::ArchivesPropose, P::ArchivesConfirm, P::ArchivesReopen,
                P::JournalView, P::SettingsDocumentary,
                P::SpaceDirection, P::SpaceKyc,
            ],
            self::DepartmentManager => [
                P::DocumentsUpload, P::DocumentsEdit, P::DocumentsDelete, P::DocumentsSubmit,
                P::DocumentsValidate, P::DocumentsDownload,
                P::FoldersCreate, P::ExercisesCreate,
            ],
            self::Collaborator => [
                P::DocumentsUpload, P::DocumentsEdit, P::DocumentsSubmit, P::DocumentsDownload,
                // Permissions délégation
                P::DelegationCreate, P::DelegationAccept, P::DelegationExecute, P::DelegationCancel,
            ],
            self::Intern => [
                P::DocumentsUpload, P::DocumentsSubmit, P::DocumentsDownload,
                // Intern peut accepter et exécuter des délégations, mais pas en créer
                P::DelegationAccept, P::DelegationExecute,
            ],
            self::Auditor => [
                P::DocumentsDownload,
            ],
        };
    }
}
