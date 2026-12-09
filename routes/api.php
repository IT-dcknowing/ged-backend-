<?php

use App\Http\Controllers\Api\V1\Admin\AccessGrantController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\ReferenceController;
use App\Http\Controllers\Api\V1\Admin\RoleController;
use App\Http\Controllers\Api\V1\Admin\UserController;
use App\Http\Controllers\Api\V1\ArchiveController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BulkDocumentController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\ClipboardController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\CompanyIdentityController;
use App\Http\Controllers\Api\V1\CompanyLogoController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DelegationController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\DocumentSearchController;
use App\Http\Controllers\Api\V1\DocumentShareController;
use App\Http\Controllers\Api\V1\DocumentTypeController;
use App\Http\Controllers\Api\V1\ExerciseController;
use App\Http\Controllers\Api\V1\ExplorerController;
use App\Http\Controllers\Api\V1\FolderController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\PermanentFolderController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\ValidationCircuitController;
use App\Http\Controllers\Api\V1\ValidationController;
use Illuminate\Support\Facades\Route;

// Audit de sécurité (09/12/2026) : limite générale par compte (ou par adresse IP sans session),
// en plus des limites propres aux actions coûteuses (AppServiceProvider::configureRateLimiting).
Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {
    Route::get('/health', HealthController::class)->name('health');

    /*
    | Authentification. Aucune route d'inscription : les comptes sont créés par
    | le Super Administrateur (règles B1, H1).
    */
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-forgot')->name('password.forgot');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.reset');

        // Accessibles même si le mot de passe temporaire n'a pas encore été changé (règle B4).
        Route::middleware(['auth:sanctum', 'account.active'])->group(function () {
            Route::get('/me', [AuthController::class, 'me'])->name('me');
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
            Route::put('/password', [PasswordController::class, 'update'])->middleware('throttle:password-update')->name('password.update');
        });
    });

    /*
    | Routes protégées : session valide, compte actif, mot de passe à jour,
    | puis permission propre à chaque route (règle E4).
    */
    Route::middleware(['auth:sanctum', 'account.active', 'password.changed', 'organization.modules'])->group(function () {
        /*
        | Mon profil (08/12/2026) : informations, photo, sessions ouvertes, dernières connexions.
        | Pour tout compte connecté, y compris ceux de la plateforme ; chacun ne modifie que le sien.
        */
        Route::prefix('profile')->name('profile.')->group(function () {
            Route::patch('/', [ProfileController::class, 'update'])->name('update');
            Route::post('/photo', [ProfileController::class, 'storePhoto'])->middleware('throttle:10,1')->name('photo.store');
            Route::delete('/photo', [ProfileController::class, 'destroyPhoto'])->name('photo.destroy');
            Route::get('/sessions', [ProfileController::class, 'sessions'])->name('sessions');
            Route::post('/sessions/close', [ProfileController::class, 'closeSessions'])->name('sessions.close');
            Route::get('/logins', [ProfileController::class, 'logins'])->name('logins');
        });
        Route::get('/users/{owner}/photo', [ProfileController::class, 'photo'])->whereNumber('owner')->name('users.photo');

        /*
        | Fonctions des organisations (04/12/2026) : refusées aux comptes de la plateforme
        | (Super Administrateur), même appelées directement (EnsureOrganizationMember).
        */
        Route::middleware('organization.member')->group(function () {
            /*
            | Départements (lot 1.3). Consultation selon le rôle (DepartmentPolicy, décision D1) ;
            | écriture avec la permission departments.manage (D2), vérifiée aussi par la Policy.
            */
            Route::get('/departments', [DepartmentController::class, 'index'])->name('departments.index');
            Route::get('/departments/{department}', [DepartmentController::class, 'show'])->name('departments.show');
            Route::middleware('permission:departments.manage')->group(function () {
                Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
                Route::patch('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
                Route::post('/departments/{department}/deactivate', [DepartmentController::class, 'deactivate'])->name('departments.deactivate');
                Route::post('/departments/{department}/activate', [DepartmentController::class, 'activate'])->name('departments.activate');
            });

            /*
            | Clients (lot 2.1). Consultation selon le périmètre du compte (ClientPolicy) ;
            | écriture avec la permission clients.manage (Super Administrateur et Responsable GED).
            */
            Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
            Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
            Route::middleware('permission:clients.manage')->group(function () {
                Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
                Route::patch('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
            });

            /*
            | Exercices annuels (lot 2.3, décisions E1 à E4 et Q-10 du 27/11/2026).
            | Un exercice par client et par année civile, avec son dossier et ses 7 rubriques.
            | Création manuelle : exercises.create (+ Policy : département du client pour le
            | Responsable de Département). Clôture et réouverture : exercises.close.
            */
            Route::get('/exercises', [ExerciseController::class, 'index'])->name('exercises.index');
            Route::get('/clients/{client}/exercises', [ExerciseController::class, 'forClient'])->name('exercises.for-client');
            Route::post('/clients/{client}/exercises', [ExerciseController::class, 'store'])
                ->middleware('permission:exercises.create')
                ->name('exercises.store');
            Route::get('/exercises/{exercise}', [ExerciseController::class, 'show'])->name('exercises.show');
            Route::middleware('permission:exercises.close')->group(function () {
                Route::post('/exercises/{exercise}/cloture', [ExerciseController::class, 'close'])->name('exercises.close');
                Route::post('/exercises/{exercise}/reouverture', [ExerciseController::class, 'reopen'])->name('exercises.reopen');
            });

            /*
            | Types documentaires (lot 3.1). Référentiels et règle de nommage.
            | Écriture réservée à settings.documentary (Responsable GED).
            | Le calcul de nom est un aperçu : jamais stocké (INC-01).
            */
            Route::get('/document-types', [DocumentTypeController::class, 'index'])->name('document-types.index');
            Route::get('/document-types/{documentType}', [DocumentTypeController::class, 'show'])->name('document-types.show');
            Route::middleware('permission:settings.documentary')->group(function () {
                Route::post('/document-types', [DocumentTypeController::class, 'store'])->name('document-types.store');
                Route::patch('/document-types/{documentType}', [DocumentTypeController::class, 'update'])->name('document-types.update');
            });
            Route::post('/document-types/compute-name', [DocumentTypeController::class, 'computeName'])->name('document-types.compute-name');
            // Paramètres (maquette : vSettings) : vue d'ensemble, réglages, renommage des catégories.
            Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
            Route::patch('/settings', [SettingsController::class, 'update'])->name('settings.update');
            Route::patch('/document-categories/{category}', [SettingsController::class, 'renameCategory'])->name('document-categories.rename');
            Route::patch('/settings/rubrics/{folder}', [SettingsController::class, 'updateRubricAccess'])->name('settings.rubrics.update');
            // Circuits de validation réutilisables (07/12/2026, série 2, point 4).
            Route::middleware('permission:settings.documentary')->group(function () {
                Route::get('/settings/validation-circuits', [ValidationCircuitController::class, 'index'])->name('validation-circuits.index');
                Route::post('/settings/validation-circuits', [ValidationCircuitController::class, 'store'])->name('validation-circuits.store');
                Route::put('/settings/validation-circuits/{circuit}', [ValidationCircuitController::class, 'update'])->name('validation-circuits.update');
                Route::delete('/settings/validation-circuits/{circuit}', [ValidationCircuitController::class, 'destroy'])->name('validation-circuits.destroy');
            });

            /*
            | Explorateur documentaire (maquette du module documents, décisions X1 à X7) :
            | Espace Clients et Espace Cabinet, dépôt guidé, visionneuse.
            | Les droits sont contrôlés par FolderPolicy et DocumentPolicy.
            */
            Route::prefix('explorer')->name('explorer.')->group(function () {
                Route::get('/clients', [ExplorerController::class, 'clients'])->name('clients');
                Route::get('/tree', [ExplorerController::class, 'tree'])->name('tree');
                Route::get('/types', [ExplorerController::class, 'types'])->name('types');
                Route::get('/documents', [ExplorerController::class, 'documents'])->name('documents');
                Route::get('/trash', [ExplorerController::class, 'trash'])->name('trash');
            });

            // Étape 2 (B1, B2) : actions groupées, déclarées avant /documents/{document} (« bulk » n'est pas un document).
            Route::prefix('documents/bulk')->name('documents.bulk.')->middleware('throttle:bulk')->group(function () {
                Route::post('/trash', [BulkDocumentController::class, 'trash'])->name('trash');
                Route::post('/move', [BulkDocumentController::class, 'move'])->name('move');
                Route::post('/submit', [BulkDocumentController::class, 'submit'])->name('submit');
                Route::post('/zip-check', [BulkDocumentController::class, 'zipCheck'])->name('zip-check');
                Route::get('/zip', [BulkDocumentController::class, 'zip'])->middleware('throttle:document-files')->name('zip');
            });
            // Copier, couper, coller dans l'Explorateur (Ctrl+C, Ctrl+X, Ctrl+V, 08/12/2026).
            Route::post('/clipboard/paste', [ClipboardController::class, 'paste'])->middleware('throttle:clipboard')->name('clipboard.paste');

            // Partage nominatif (série 2, point 6.1), déclaré avant /documents/{document}.
            Route::get('/documents/shared', [DocumentShareController::class, 'sharedWithMe'])->name('documents.shared');
            Route::get('/documents/share-recipients', [DocumentShareController::class, 'recipients'])->name('documents.share-recipients');
            Route::get('/documents/validators', [DocumentController::class, 'validators'])->name('documents.validators');
            Route::get('/documents/{document}/shares', [DocumentShareController::class, 'index'])->name('documents.shares.index');
            Route::post('/documents/{document}/shares', [DocumentShareController::class, 'store'])->name('documents.shares.store');
            Route::delete('/documents/{document}/shares/{user}', [DocumentShareController::class, 'destroy'])->whereNumber('user')->name('documents.shares.destroy');
            Route::post('/documents', [DocumentController::class, 'store'])->middleware('throttle:document-upload')->name('documents.store');
            Route::get('/documents/{document}', [DocumentController::class, 'show'])->name('documents.show');
            Route::get('/documents/{document}/preview', [DocumentController::class, 'preview'])->middleware('throttle:document-files')->name('documents.preview');
            Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->middleware('throttle:document-files')->name('documents.download');
            Route::post('/documents/{document}/move', [DocumentController::class, 'move'])->name('documents.move');
            // INC-07 : modification des métadonnées (date, tiers, libellé, montant), nom recalculé.
            Route::patch('/documents/{document}', [DocumentController::class, 'update'])->name('documents.update');
            // En-tête (maquette : renderHeader) : recherche globale et notifications du compte.
            Route::get('/search', SearchController::class)->middleware('throttle:search')->name('search');
            // Recherche documentaire avancée (série 2, point 20) : mots, filtres, extraits, page par page.
            Route::get('/search/documents', [DocumentSearchController::class, 'index'])->middleware('throttle:document-search')->name('search.documents');
            Route::get('/search/documents/filters', [DocumentSearchController::class, 'filters'])->name('search.documents.filters');
            Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
            Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id')->name('notifications.read');
            // Dossiers permanents (maquette : vPermanent) : une ligne par client du périmètre.
            Route::get('/permanent-folders', [PermanentFolderController::class, 'index'])->name('permanent-folders.index');
            // Archives (maquette : vArchives) : candidats, archivés, proposition, retrait, refus, confirmation, réouverture.
            Route::get('/archives', [ArchiveController::class, 'index'])->name('archives.index');
            Route::get('/archives/summary', [ArchiveController::class, 'summary'])->name('archives.summary');
            Route::post('/exercises/{exercise}/archive/propose', [ArchiveController::class, 'propose'])->name('archives.propose');
            Route::post('/exercises/{exercise}/archive/withdraw', [ArchiveController::class, 'withdraw'])->name('archives.withdraw');
            Route::post('/exercises/{exercise}/archive/refuse', [ArchiveController::class, 'refuse'])->name('archives.refuse');
            Route::post('/exercises/{exercise}/archive/confirm', [ArchiveController::class, 'confirm'])->name('archives.confirm');
            Route::post('/exercises/{exercise}/archive/reopen', [ArchiveController::class, 'reopen'])->name('archives.reopen');
            // Validations (maquette : vValidations) : files de validation, décisions, soumission, examen.
            Route::get('/validations', [ValidationController::class, 'index'])->name('validations.index');
            Route::get('/validations/summary', [ValidationController::class, 'summary'])->name('validations.summary');
            Route::get('/documents/{document}/decisions', [ValidationController::class, 'decisions'])->name('documents.decisions');
            Route::post('/documents/{document}/submit', [ValidationController::class, 'submit'])->name('documents.submit');
            Route::post('/documents/{document}/take', [ValidationController::class, 'take'])->name('documents.take');
            Route::post('/documents/{document}/approve', [ValidationController::class, 'approve'])->name('documents.approve');
            Route::post('/documents/{document}/reject', [ValidationController::class, 'reject'])->name('documents.reject');
            Route::post('/documents/{document}/correction', [ValidationController::class, 'requestCorrection'])->name('documents.correction');
            // Lot 3.3 : historique des versions, nouvelle version (documents.edit), téléchargement d'une version.
            Route::get('/documents/{document}/versions', [DocumentController::class, 'versions'])->name('documents.versions');
            Route::post('/documents/{document}/versions', [DocumentController::class, 'addVersion'])->middleware('throttle:document-upload')->name('documents.versions.store');
            Route::get('/documents/{document}/versions/{version}/download', [DocumentController::class, 'downloadVersion'])->whereNumber('version')->middleware('throttle:document-files')->name('documents.versions.download');
            // Étape 2 (B3) : restauration d'une ancienne version en nouvelle version.
            Route::post('/documents/{document}/versions/{version}/restore', [DocumentController::class, 'restoreVersion'])->whereNumber('version')->name('documents.versions.restore');
            // Lot 3.6 : suppression logique et restauration depuis la corbeille (documents.delete).
            Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');
            Route::post('/documents/{id}/restore', [DocumentController::class, 'restore'])->whereNumber('id')->name('documents.restore');

            /*
            | Arborescence. Consultation filtrée par FolderPolicy ; dossiers ajoutés avec folders.create
            | (4 niveaux sous le dossier client, 3 dans l'Espace Cabinet).
            */
            Route::get('/folders', [FolderController::class, 'index'])->name('folders.index');
            Route::get('/folders/{folder}', [FolderController::class, 'show'])->name('folders.show');
            Route::middleware('permission:folders.create')->group(function () {
                Route::post('/folders', [FolderController::class, 'store'])->name('folders.store');
                Route::patch('/folders/{folder}', [FolderController::class, 'update'])->name('folders.update');
                Route::post('/folders/{folder}/move', [FolderController::class, 'move'])->name('folders.move');
                Route::delete('/folders/{folder}', [FolderController::class, 'destroy'])->name('folders.destroy');
            });

        });

        /*
        | Groupes d'utilisateurs et rôles (référence).
        | Super administrateur uniquement.
        */
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::middleware('permission:users.manage')->group(function () {
                Route::get('/users', [UserController::class, 'index'])->name('users.index');
                Route::post('/users', [UserController::class, 'store'])->middleware('response.early')->name('users.store');
                Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
                Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
                Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
                Route::post('/users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
                Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware(['throttle:invitations', 'response.early'])->name('users.reset-password');
                Route::post('/users/{user}/unlock', [UserController::class, 'unlock'])->name('users.unlock');
                // Étape B (M4) : transmission du statut de compte principal, par le compte principal lui-même.
                Route::post('/users/{user}/transfer-primary', [UserController::class, 'transferPrimary'])->name('users.transfer-primary');
                // Étape D (M3) : groupes d'utilisateurs, membres et règles de connexion.
                Route::get('/roles', [RoleController::class, 'index'])->name('roles');
                Route::get('/roles/{role}/members', [RoleController::class, 'members'])->name('roles.members');
                Route::get('/login-rules', [RoleController::class, 'loginRules'])->name('login-rules');
                Route::get('/departments', [ReferenceController::class, 'departments'])->name('departments');
            });

            Route::middleware('permission:roles.manage')->group(function () {
                Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
                Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
                Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
            });

            Route::put('/users/{user}/permissions', [RoleController::class, 'updateUserPermissions'])
                ->middleware('permission:habilitations.manage')
                ->name('users.permissions');

            // Droits des groupes propres à l'organisation du compte (02/12/2026).
            Route::middleware(['organization.member', 'permission:habilitations.manage'])->group(function () {
                Route::put('/roles/{role}/organisation', [RoleController::class, 'customize'])->name('roles.organisation.update');
                Route::delete('/roles/{role}/organisation', [RoleController::class, 'resetCustomization'])->name('roles.organisation.reset');
            });

            Route::middleware(['organization.member', 'permission:access-grants.manage'])->group(function () {
                Route::get('/access-grants', [AccessGrantController::class, 'index'])->name('access-grants.index');
                Route::get('/access-grants/targets', [AccessGrantController::class, 'targets'])->name('access-grants.targets');
                Route::post('/access-grants', [AccessGrantController::class, 'store'])->name('access-grants.store');
                Route::delete('/access-grants/{grant}', [AccessGrantController::class, 'destroy'])->name('access-grants.destroy');
            });

            // Journal d'activité (maquette : vJournal) : liste, listes des filtres, export CSV journalisé.
            Route::middleware('permission:journal.view')->group(function () {
                Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
                Route::get('/audit-logs/options', [AuditLogController::class, 'options'])->name('audit-logs.options');
                Route::get('/audit-logs/export', [AuditLogController::class, 'export'])->middleware('throttle:exports')->name('audit-logs.export');
            });
        });

        /*
        | Compagnies (étape A, M1) : réservé au Super Administrateur de la plateforme.
        | Création avec arborescence et référentiels, modification (code définitif),
        | désactivation et réactivation, création des Administrateurs de compagnie.
        */
        Route::middleware('permission:companies.manage')->group(function () {
            Route::get('/companies', [CompanyController::class, 'index'])->name('companies.index');
            Route::post('/companies', [CompanyController::class, 'store'])->name('companies.store');
            Route::get('/companies/{company}', [CompanyController::class, 'show'])->name('companies.show');
            Route::patch('/companies/{company}', [CompanyController::class, 'update'])->name('companies.update');
            Route::post('/companies/{company}/deactivate', [CompanyController::class, 'deactivate'])->name('companies.deactivate');
            Route::post('/companies/{company}/activate', [CompanyController::class, 'activate'])->name('companies.activate');
            Route::post('/companies/{company}/administrators', [CompanyController::class, 'storeAdministrator'])->middleware('response.early')->name('companies.administrators.store');
            Route::get('/companies/{company}/logo', [CompanyLogoController::class, 'show'])->name('companies.logo.show');
            Route::post('/companies/{company}/logo', [CompanyLogoController::class, 'update'])->middleware('throttle:10,1')->name('companies.logo.update');
            Route::delete('/companies/{company}/logo', [CompanyLogoController::class, 'destroy'])->name('companies.logo.destroy');
            // Fiche d'identité (02/12/2026) : cachet de chaque organisation.
            Route::get('/companies/{company}/stamp', [CompanyIdentityController::class, 'showStamp'])->name('companies.stamp.show');
            Route::post('/companies/{company}/stamp', [CompanyIdentityController::class, 'updateStamp'])->middleware('throttle:10,1')->name('companies.stamp.update');
            Route::delete('/companies/{company}/stamp', [CompanyIdentityController::class, 'destroyStamp'])->name('companies.stamp.destroy');
        });

        /*
        | Logo de « ma compagnie » (étape C, M9) : affiché pour tout compte de la compagnie,
        | importé, remplacé ou retiré par l'Administrateur de compagnie (settings.manage).
        */
        Route::get('/company/logo', [CompanyLogoController::class, 'showOwn'])->middleware('organization.member')->name('company.logo.show');
        Route::middleware(['organization.member', 'permission:settings.manage'])->group(function () {
            Route::post('/company/logo', [CompanyLogoController::class, 'updateOwn'])->middleware('throttle:10,1')->name('company.logo.update');
            Route::delete('/company/logo', [CompanyLogoController::class, 'destroyOwn'])->name('company.logo.destroy');
            // Fiche d'identité de mon organisation (02/12/2026) ; le cachet n'est servi qu'à l'Administrateur.
            Route::get('/company/identity', [CompanyIdentityController::class, 'show'])->name('company.identity.show');
            Route::patch('/company/identity', [CompanyIdentityController::class, 'update'])->name('company.identity.update');
            Route::get('/company/stamp', [CompanyIdentityController::class, 'showOwnStamp'])->name('company.stamp.show');
            Route::post('/company/stamp', [CompanyIdentityController::class, 'updateOwnStamp'])->name('company.stamp.update');
            Route::delete('/company/stamp', [CompanyIdentityController::class, 'destroyOwnStamp'])->name('company.stamp.destroy');
        });

        /*
        | Délégations entre utilisateurs (décision M6) : DÉSACTIVÉES (décision L4 du 30/11/2026).
        | Le code d'avant le plan est conservé mais ses routes ne sont pas exposées tant que le
        | module n'est pas refait selon M6 (une permission, une cible, une échéance, acceptation,
        | usage unique). Routes d'origine, à réactiver à l'étape F :
        |   POST /delegations                      DelegationController@store
        |   GET  /delegations/my-pending           DelegationController@myPending
        |   POST /delegations/{id}/execute         DelegationController@execute  (delegation.execute)
        |   POST /delegations/{id}/cancel          DelegationController@cancel   (delegation.cancel)
        */

        /*
        | Tableau de bord (étape E) : indicateurs du périmètre du compte, activité, alertes.
        */
        Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard.show');
    });
});
