<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de sécurité de toutes les réponses de l'API (audit de sécurité du 09/12/2026).
 *
 * - Clickjacking : aucune page étrangère ne peut afficher l'API dans un cadre (X-Frame-Options et
 *   frame-ancestors) ; l'aperçu des documents reste possible dans l'interface (même origine).
 * - Pas d'interprétation du type de contenu par le navigateur (nosniff), pas d'adresse transmise
 *   à un autre site (Referrer-Policy), ni caméra, ni micro, ni position (Permissions-Policy).
 * - HTTPS imposé au navigateur pour un an (HSTS), seulement sur une requête déjà en HTTPS.
 * - Réponse JSON : aucune ressource ne peut s'y exécuter (default-src 'none'). Les réponses qui
 *   fixent déjà leur propre politique (aperçu, téléchargement) la gardent, complétée.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if (! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        $policy = $headers->get('Content-Security-Policy');

        if ($policy === null) {
            $isJson = str_contains((string) $headers->get('Content-Type'), 'json');
            $headers->set('Content-Security-Policy', $isJson ? "default-src 'none'; frame-ancestors 'none'" : "frame-ancestors 'self'");
        } elseif (! str_contains($policy, 'frame-ancestors')) {
            $headers->set('Content-Security-Policy', rtrim($policy, '; ')."; frame-ancestors 'self'");
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
