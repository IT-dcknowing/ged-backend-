<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Déconnexion après inactivité (règle E1, 30 minutes par défaut : SESSION_LIFETIME).
 *
 * La durée de vie de la session repart à chaque requête ; or l'interface interroge le serveur
 * toutes les minutes (notifications, pastilles du menu). Sans ce contrôle, un onglet resté ouvert
 * gardait la session indéfiniment. Seules les requêtes de l'utilisateur comptent comme activité :
 * celles que l'interface envoie d'elle-même portent l'en-tête X-GED-Background et ne prolongent
 * pas la session. Au-delà du délai, la session est fermée et l'API répond 401 SESSION_EXPIRED.
 */
class EnforceIdleTimeout
{
    public const KEY = 'ged.last_activity';

    public const BACKGROUND_HEADER = 'X-GED-Background';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        // Compte authentifié de l'API (garde Sanctum, qui lit la session de la SPA). L'activité est
        // enregistrée pour ce compte seulement : un autre compte sur la session repart de zéro.
        $userId = $request->user('sanctum')?->getAuthIdentifier();
        $last = $this->lastActivity($request, $userId);

        if ($userId !== null && $last !== null && now()->getTimestamp() - $last >= self::limit()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // Déconnexion demandée par l'interface au terme du délai : la session est fermée, rien à refuser.
            if ($request->is('api/v1/auth/logout')) {
                return response()->noContent();
            }

            return response()->json([
                'message' => 'Votre session a expiré après '.intdiv(self::limit(), 60).' minutes d\'inactivité. Reconnectez-vous.',
                'code' => 'SESSION_EXPIRED',
            ], 401);
        }

        $response = $next($request);

        // Activité de l'utilisateur (connexion comprise) ; un rafraîchissement automatique ne
        // compte que s'il n'y a encore aucune activité enregistrée.
        // Après une connexion, le compte n'est connu que du garde de session.
        $userId ??= Auth::guard('web')->id();

        if ($request->hasSession() && $userId !== null
            && (! $request->headers->has(self::BACKGROUND_HEADER) || $this->lastActivity($request, $userId) === null)) {
            $request->session()->put(self::KEY, ['user' => $userId, 'at' => now()->getTimestamp()]);
        }

        return $response;
    }

    private function lastActivity(Request $request, int|string|null $userId): ?int
    {
        $value = $request->session()->get(self::KEY);

        return is_array($value) && $userId !== null && (string) ($value['user'] ?? '') === (string) $userId
            ? (int) ($value['at'] ?? 0)
            : null;
    }

    /** Délai d'inactivité en secondes. */
    public static function limit(): int
    {
        return max(1, (int) config('session.lifetime')) * 60;
    }
}
