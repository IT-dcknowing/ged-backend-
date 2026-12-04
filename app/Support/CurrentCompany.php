<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\Auth;
use LogicException;

/**
 * Compagnie du compte connecté (étape A).
 */
final class CurrentCompany
{
    public static function hasUser(): bool
    {
        return Auth::hasUser();
    }

    /**
     * Compagnie du compte connecté ; null pour un compte global ou sans session.
     */
    public static function id(): ?int
    {
        $id = Auth::user()?->company_id;

        return $id === null ? null : (int) $id;
    }

    /**
     * Compagnie d'une nouvelle donnée métier quand le code ne l'a pas indiquée : celle du compte
     * connecté. Hors session (commandes, seeders), la seule compagnie existante.
     *
     * Un compte de la plateforme (sans organisation) n'écrit jamais dans une organisation par
     * déduction : avant le 04/12/2026, un département créé par le Super Administrateur était rangé
     * en silence dans la seule compagnie existante, ou provoquait une erreur 500 s'il y en avait plusieurs.
     *
     * @throws LogicException si la compagnie ne peut pas être déterminée sans ambiguïté
     */
    public static function idForNewRecord(): int
    {
        if ($id = self::id()) {
            return $id;
        }

        if (self::hasUser()) {
            throw new LogicException('Un compte sans organisation ne peut pas créer de donnée d\'organisation.');
        }

        $ids = Company::query()->limit(2)->pluck('id');

        if ($ids->count() === 1) {
            return (int) $ids->first();
        }

        throw new LogicException('La compagnie de cette donnée doit être indiquée explicitement.');
    }
}
