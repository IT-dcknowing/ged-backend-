<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Réponse remise au navigateur avant le travail fait après elle (08/12/2026), par exemple l'envoi d'une
 * invitation par e-mail. Avec PHP-FPM ou LiteSpeed, PHP ferme la connexion de lui-même ; ailleurs (serveur
 * de développement, Apache avec mod_php), la longueur annoncée et « Connection: close » permettent au
 * navigateur de considérer la réponse complète sans attendre la fin du script.
 */
class FinishResponseEarly
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $content = $response->getContent();

        if (is_string($content) && ! $response->headers->has('Content-Encoding')) {
            $response->headers->set('Content-Length', (string) strlen($content));
            $response->headers->set('Connection', 'close');
        }

        return $response;
    }
}
