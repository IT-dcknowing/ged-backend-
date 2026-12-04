<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Une seule transaction par requête d'écriture de l'API (optimisation du 01/12/2026).
 *
 * Une action enregistrait plusieurs lignes validées séparément (la donnée, le journal, la
 * notification...) : autant de synchronisations du disque par le serveur MySQL. Regroupées, elles
 * n'en coûtent qu'une.
 *
 * Une erreur levée par un contrôleur est déjà transformée en réponse par le routage avant de
 * revenir ici. Un refus (422, 403, 409...) est validé comme avant : ce qui était enregistré lors
 * d'un refus (journal d'une connexion échouée, compteur de verrouillage, virus détecté) l'est
 * toujours. Une erreur du serveur (500, 503) annule en revanche toute la requête (04/12/2026) :
 * aucune écriture à moitié faite n'est conservée. Les tâches de la file ne partent qu'après la
 * validation (afterCommit) : elles sont abandonnées avec une requête annulée.
 */
class SingleTransactionWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        DB::beginTransaction();

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if ($response->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $response;
    }
}
