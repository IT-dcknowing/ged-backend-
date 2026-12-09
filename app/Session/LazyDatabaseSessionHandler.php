<?php

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * Sessions en base de données, sans écriture inutile (optimisation du 01/12/2026).
 *
 * Le gestionnaire de Laravel réécrit la ligne de session à la fin de CHAQUE requête, même quand
 * rien n'a changé : une écriture (et une synchronisation disque) par clic. Ici, la ligne n'est
 * réécrite que si le contenu de la session a changé, ou si sa dernière activité date de plus d'une
 * minute (la durée de vie de 60 minutes et le décompte des sessions ouvertes restent exacts à la
 * minute près).
 */
class LazyDatabaseSessionHandler extends DatabaseSessionHandler
{
    /** Délai minimal entre deux mises à jour de la seule dernière activité. */
    public const TOUCH_INTERVAL = 60;

    private ?string $loadedPayload = null;

    private ?int $loadedActivity = null;

    public function read($sessionId): string|false
    {
        // Gestionnaire réutilisé d'une requête à l'autre (tests, processus longs) : état remis à zéro.
        $this->exists = false;
        $this->loadedPayload = null;
        $this->loadedActivity = null;

        $session = (object) $this->getQuery()->find($sessionId);

        if ($this->expired($session)) {
            $this->exists = true;

            return '';
        }

        if (isset($session->payload)) {
            $this->exists = true;
            $this->loadedPayload = (string) $session->payload;
            $this->loadedActivity = (int) $session->last_activity;

            return base64_decode($session->payload);
        }

        return '';
    }

    public function write($sessionId, $data): bool
    {
        if ($this->exists
            && $this->loadedPayload !== null
            && hash_equals($this->loadedPayload, base64_encode($data))
            && $this->loadedActivity !== null
            && $this->currentTime() - $this->loadedActivity < self::TOUCH_INTERVAL) {
            return true;
        }

        $this->loadedPayload = base64_encode($data);
        $this->loadedActivity = $this->currentTime();

        return parent::write($sessionId, $data);
    }

    public function destroy($sessionId): bool
    {
        $this->loadedPayload = null;
        $this->loadedActivity = null;

        return parent::destroy($sessionId);
    }
}
