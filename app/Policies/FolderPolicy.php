<?php

namespace App\Policies;

use App\Enums\FolderKind;
use App\Enums\PermissionName;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\PerimeterService;

/**
 * Droits sur les dossiers (lot 2.2).
 *
 * Consultation : l'arborescence suit la matrice validée le 25/11/2026 (espaces
 * restreints) et ClientPolicy pour les dossiers clients.
 * Accès exceptionnel via access_grants (lot 2.4) : un grant sur un dossier ou
 * sur son client associé donne accès à ce dossier.
 *
 * Création : permission folders.create, dossier parent accessible, non verrouillé,
 * hors modèle, et profondeur maximale de 4 niveaux (Q-05). Aucun dossier de
 * niveau 1 ou 2 n'est créé par un utilisateur (CDC 4.3).
 *
 * Audit de sécurité (09/12/2026) : créer, renommer, déplacer, copier ou supprimer un dossier
 * demande un droit d'écriture sur ce dossier (PerimeterService::canWrite), et non la seule
 * visibilité : un accès en consultation seule, ou un dossier parent affiché pour la navigation,
 * ne permettait plus seulement de lire.
 */
class FolderPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Folder $folder): bool
    {
        // Lot 2.4 : le périmètre (rôle et accès nominatifs) est calculé par le scope visibleTo.
        return Folder::query()->visibleTo($user)->whereKey($folder->getKey())->exists();
    }

    public function create(User $user, Folder $parent): bool
    {
        return $user->hasPermissionTo(PermissionName::FoldersCreate->value)
            && $this->writable($user, $parent)
            && ! $parent->is_read_only
            && $parent->kind !== FolderKind::Inbox;
    }

    /**
     * Renommer, déplacer ou supprimer un dossier (décision X2) : folders.create et droit d'écriture
     * sur le dossier.
     */
    public function manage(User $user, Folder $folder): bool
    {
        return $user->hasPermissionTo(PermissionName::FoldersCreate->value) && $this->writable($user, $folder);
    }

    /**
     * Contenu accessible (pas seulement affiché pour la navigation) et ouvert en écriture.
     */
    private function writable(User $user, Folder $folder): bool
    {
        return Folder::query()->accessibleTo($user)->whereKey($folder->getKey())->exists()
            && PerimeterService::canWrite($user, $folder);
    }
}
