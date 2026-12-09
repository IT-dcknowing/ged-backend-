<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\Document;
use App\Models\User;
use App\Services\Organisation\DocumentValidationService;
use App\Support\AccessCache;

/**
 * Accès aux documents (lot 3.2) : un document suit les droits de son dossier.
 *
 * - Consulter (fiche, visionneuse) : voir le dossier (portée du groupe, dossiers restreints).
 * - Télécharger : documents.download en plus.
 * - Déposer : documents.upload ; déplacer et ajouter une version : documents.edit.
 * - Compte de la plateforme : aucun accès au contenu (D4).
 * - Audit de sécurité (09/12/2026) : partager, modifier, ajouter une version, déplacer, supprimer
 *   ou restaurer demande un droit d'écriture sur le dossier ; un accès en consultation seule ne
 *   permet que de lire (et de télécharger avec documents.download).
 */
class DocumentPolicy
{
    /**
     * Consultation : document du périmètre, ou partagé nommément avec le compte (série 2, point 6.1).
     */
    public function view(User $user, Document $document): bool
    {
        return $this->inPerimeter($user, $document)
            || (! $user->isPlatformAccount() && isset(AccessCache::sharedDocumentIds($user)[(int) $document->id]));
    }

    /**
     * Document d'un dossier accessible au compte. Toute action autre que consulter ou télécharger
     * (modifier, déplacer, supprimer, soumettre, valider, partager) exige le périmètre : un partage
     * ne donne que la consultation.
     */
    private function inPerimeter(User $user, Document $document): bool
    {
        // Dossiers accessibles calculés une fois par requête (AccessCache) : une liste de documents
        // ne relance plus la même requête pour chaque document et chaque action.
        return ! $user->isPlatformAccount()
            && isset(AccessCache::accessibleFolderIds($user)[(int) $document->folder_id]);
    }

    /**
     * Dossier du document ouvert en écriture au compte (pas un accès en consultation seule).
     */
    private function writable(User $user, Document $document): bool
    {
        return $this->inPerimeter($user, $document) && AccessCache::canWrite($user, (int) $document->folder_id);
    }

    /**
     * Partager un document avec des collaborateurs : document du périmètre ouvert en écriture, avec
     * le droit de déposer ou de modifier des documents.
     */
    public function share(User $user, Document $document): bool
    {
        return $this->writable($user, $document)
            && ($user->checkPermissionTo(PermissionName::DocumentsUpload->value) || $user->checkPermissionTo(PermissionName::DocumentsEdit->value));
    }

    public function download(User $user, Document $document): bool
    {
        return $user->checkPermissionTo(PermissionName::DocumentsDownload->value) && $this->view($user, $document);
    }

    public function create(User $user): bool
    {
        return ! $user->isPlatformAccount() && $user->checkPermissionTo(PermissionName::DocumentsUpload->value);
    }

    public function move(User $user, Document $document): bool
    {
        return $user->checkPermissionTo(PermissionName::DocumentsEdit->value) && $this->writable($user, $document)
            && $this->unlocked($user, $document);
    }

    /**
     * Copier un document (Ctrl+C, 08/12/2026) : la copie est un nouveau dépôt, d'où documents.upload,
     * sur un document du périmètre (un partage nominatif ne donne que la consultation).
     */
    public function copy(User $user, Document $document): bool
    {
        return $user->checkPermissionTo(PermissionName::DocumentsUpload->value) && $this->inPerimeter($user, $document);
    }

    /**
     * Métadonnées (INC-07, décisions L1 à L3) : date, tiers, libellé, montant. Document validé :
     * son valideur ou le Responsable GED (settings.documentary) seulement ; sinon documents.edit.
     */
    public function updateMetadata(User $user, Document $document): bool
    {
        if (! $this->writable($user, $document)) {
            return false;
        }

        if ($document->status === Document::STATUS_APPROVED) {
            return $document->validator_id === $user->id || $user->checkPermissionTo(PermissionName::SettingsDocumentary->value);
        }

        return $user->checkPermissionTo(PermissionName::DocumentsEdit->value);
    }

    /**
     * Document validé (décision L3) : déplacement et corbeille réservés au Responsable GED et à
     * l'Administrateur de compagnie (settings.documentary), avec un motif obligatoire.
     */
    private function unlocked(User $user, Document $document): bool
    {
        return $document->status !== Document::STATUS_APPROVED || $user->checkPermissionTo(PermissionName::SettingsDocumentary->value);
    }

    /**
     * Nouvelle version depuis la fiche (lot 3.3) : documents.edit, comme le déplacement.
     */
    public function addVersion(User $user, Document $document): bool
    {
        return $user->checkPermissionTo(PermissionName::DocumentsEdit->value) && $this->writable($user, $document);
    }

    /**
     * Soumettre un brouillon : son déposant, avec documents.submit.
     */
    public function submit(User $user, Document $document): bool
    {
        return in_array($document->status, [Document::STATUS_DRAFT, Document::STATUS_CORRECTION], true)
            && $document->depositor_id === $user->id
            && $user->checkPermissionTo(PermissionName::DocumentsSubmit->value)
            && $this->inPerimeter($user, $document);
    }

    /**
     * Prendre en charge, approuver ou rejeter (décision du 30/11/2026) : documents.validate, document
     * du périmètre de validation, en attente ou en vérification, jamais son propre dépôt.
     */
    public function validate(User $user, Document $document): bool
    {
        return in_array($document->status, [Document::STATUS_PENDING, Document::STATUS_REVIEW], true)
            && ! DocumentValidationService::isOwnDeposit($document, $user)
            && $this->inValidationScope($user, $document);
    }

    /**
     * Même règle que Document::scopeValidatableBy, évaluée en mémoire (aucune requête par document).
     */
    private function inValidationScope(User $user, Document $document): bool
    {
        if ($user->isPlatformAccount() || ! $user->checkPermissionTo(PermissionName::DocumentsValidate->value) || ! $this->inPerimeter($user, $document)) {
            return false;
        }

        // Circuits (07/12/2026, série 2, point 4) : le valideur dépend de l'étape en cours.
        return DocumentValidationService::matchesStep($user, $document);
    }

    /**
     * Suppression logique et restauration depuis la corbeille (lot 3.6, MAN-04) : documents.delete.
     */
    public function delete(User $user, Document $document): bool
    {
        return $user->checkPermissionTo(PermissionName::DocumentsDelete->value) && $this->writable($user, $document)
            && $this->unlocked($user, $document);
    }

    public function restore(User $user, Document $document): bool
    {
        return $this->delete($user, $document);
    }
}
