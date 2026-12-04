<?php

namespace App\Support;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\AuditLog;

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
    public static function target(AuditLog $log): ?string
    {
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
    public static function details(AuditLog $log): array
    {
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
