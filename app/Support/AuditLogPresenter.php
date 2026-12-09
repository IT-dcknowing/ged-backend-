<?php

namespace App\Support;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\User;

/**
 * Présentation d'une entrée du journal pour l'écran « Journal d'activité » (maquette : vJournal) :
 * catégorie de l'action, objet concerné, informations détaillées sans donnée sensible.
 */
class AuditLogPresenter
{
    public const CATEGORIES = [
        'auth' => 'Connexion et sécurité',
        'accounts' => 'Comptes et droits',
        'organisation' => 'Organisation',
        'documents' => 'Documents',
        'company' => 'Compagnie et plateforme',
        'journal' => 'Journal',
    ];

    /** Clés jamais affichées, par précaution. */
    private const HIDDEN_KEYS = ['token', 'password', 'current_password', 'new_password'];

    /** Objet d'une entrée masquée (document ou dossier auquel le lecteur n'a pas accès). */
    public const CONFIDENTIAL_TARGET = 'Élément confidentiel';

    /** Informations conservées d'une entrée masquée : aucune ne révèle le contenu. */
    private const CONFIDENTIAL_KEPT = ['step', 'version', 'count', 'truncated'];

    /**
     * Audit de sécurité (09/12/2026) : une entrée qui cite un document ou un dossier que le lecteur
     * ne peut pas ouvrir (espace restreint RH, Direction, KYC, Archives, dossier d'un autre service)
     * est masquée : ni nom, ni chemin, ni motif. Le compte de la plateforme ne voit jamais le
     * contenu documentaire des organisations.
     */
    public static function hiddenFrom(AuditLog $log, ?User $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        $folders = self::folderIds($log->details ?? []);

        if ($folders === []) {
            return false;
        }

        if ($viewer->isPlatformAccount()) {
            return true;
        }

        $accessible = AccessCache::accessibleFolderIds($viewer);

        foreach ($folders as $id) {
            if (isset($accessible[$id])) {
                continue;
            }

            // Dossier supprimé depuis : plus de droits à vérifier ; montré aux seuls comptes qui
            // voient toute l'organisation.
            if (AccessCache::folderExists($viewer, $id) || ! $viewer->hasCompanyWideScope()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dossiers cités par une entrée : référence de dossier (id et chemin) ou dossier d'un document.
     *
     * @param  array<array-key, mixed>  $details
     * @return list<int>
     */
    private static function folderIds(array $details): array
    {
        $ids = [];

        array_walk($details, function ($value) use (&$ids) {
            if (! is_array($value)) {
                return;
            }

            if (isset($value['folder_id']) && is_numeric($value['folder_id'])) {
                $ids[] = (int) $value['folder_id'];
            }

            if (isset($value['id'], $value['path']) && is_numeric($value['id'])) {
                $ids[] = (int) $value['id'];
            }

            array_push($ids, ...self::folderIds($value));
        });

        return array_values(array_unique($ids));
    }

    public static function category(AuditEvent $event): string
    {
        $value = $event->value;

        return match (true) {
            str_starts_with($value, 'auth.') => 'auth',
            str_starts_with($value, 'document.') => 'documents',
            str_starts_with($value, 'journal.') => 'journal',
            str_starts_with($value, 'platform.'), str_starts_with($value, 'admin.company.') => 'company',
            str_starts_with($value, 'admin.user.'), str_starts_with($value, 'admin.role.'), str_starts_with($value, 'admin.access-grant.') => 'accounts',
            default => 'organisation',
        };
    }

    /**
     * Objet concerné : document, dossier, client, département, compagnie, groupe, exercice ou compte.
     */
    public static function target(AuditLog $log, ?User $viewer = null): ?string
    {
        if (self::hiddenFrom($log, $viewer)) {
            return self::CONFIDENTIAL_TARGET;
        }

        $d = $log->details ?? [];

        foreach (['document', 'folder', 'client', 'department', 'company'] as $key) {
            if (is_array($d[$key] ?? null)) {
                return self::reference($d[$key]);
            }
        }

        if (is_array($d['exercise'] ?? null)) {
            $exercise = $d['exercise'];

            return trim('Exercice '.($exercise['annee'] ?? '').' '.($exercise['client_code'] ?? ''));
        }

        if (is_string($d['role'] ?? null) && str_starts_with($log->event->value, 'admin.role.')) {
            return 'Groupe '.$d['role'];
        }

        if ($log->event === AuditEvent::JournalExported) {
            return 'Journal d\'activité ('.($d['count'] ?? 0).' entrées)';
        }

        // Compte concerné, s'il diffère de l'auteur (création, désactivation, verrouillage...).
        if ($log->user !== null && $log->user_id !== $log->actor_id) {
            return $log->user->name.' ('.$log->user->email.')';
        }

        // Action sur son propre compte (connexion, mot de passe) : l'auteur suffit. Sans compte
        // connu (tentative avec une adresse inconnue), l'adresse saisie est l'objet concerné.
        return $log->user_id !== null && $log->user_id === $log->actor_id ? null : $log->email;
    }

    /**
     * Informations enregistrées, sans les clés sensibles.
     *
     * @return array<string, mixed>
     */
    public static function details(AuditLog $log, ?User $viewer = null): array
    {
        if (self::hiddenFrom($log, $viewer)) {
            $kept = array_filter(
                array_intersect_key($log->details ?? [], array_flip(self::CONFIDENTIAL_KEPT)),
                fn ($value) => is_scalar($value),
            );

            return ['confidentiel' => 'Détails masqués : document ou dossier d\'un espace auquel vous n\'avez pas accès.'] + $kept;
        }

        return self::readable(array_diff_key($log->details ?? [], array_flip(self::HIDDEN_KEYS)));
    }

    /**
     * Identifiants internes des permissions (documents.upload…) remplacés par leur intitulé
     * (04/12/2026) : le journal enregistre l'identifiant, l'écran montre un libellé compréhensible.
     *
     * @param  array<array-key, mixed>  $details
     * @return array<array-key, mixed>
     */
    private static function readable(array $details): array
    {
        return array_map(fn ($value) => match (true) {
            is_array($value) => self::readable($value),
            is_string($value) => PermissionName::tryFrom($value)?->label() ?? RoleName::tryFrom($value)?->label() ?? $value,
            default => $value,
        }, $details);
    }

    /**
     * @param  array<string, mixed>  $reference
     */
    private static function reference(array $reference): string
    {
        if (isset($reference['path']) && is_string($reference['path'])) {
            return $reference['path'];
        }

        return implode(' · ', array_filter([$reference['code'] ?? null, $reference['name'] ?? null], fn ($v) => filled($v)))
            ?: '#'.($reference['id'] ?? '');
    }
}
