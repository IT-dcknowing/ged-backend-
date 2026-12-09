<?php

use App\Exceptions\ServerConfigurationException;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureOrganizationMember;
use App\Http\Middleware\EnsureOrganizationModule;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SingleTransactionWrites;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Authentification Sanctum par cookie de session pour la SPA servie sur le même domaine.
        $middleware->statefulApi();

        // Une seule transaction (une seule synchronisation disque) par requête d'écriture.
        $middleware->appendToGroup('api', SingleTransactionWrites::class);

        // Déconnexion après 60 minutes d'inactivité réelle (règle E1) : les rafraîchissements
        // automatiques de l'interface (en-tête X-GED-Background) ne prolongent pas la session.
        $middleware->appendToGroup('api', EnforceIdleTimeout::class);

        // En-têtes de sécurité sur toutes les réponses (audit de sécurité du 09/12/2026).
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'account.active' => EnsureAccountIsActive::class,
            'password.changed' => EnsurePasswordIsChanged::class,
            'organization.modules' => EnsureOrganizationModule::class,
            'organization.member' => EnsureOrganizationMember::class,
            'permission' => PermissionMiddleware::class,
            'response.early' => \App\Http\Middleware\FinishResponseEarly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($isApi);

        // Réponses d'erreur en français, avec un code exploitable par le frontend.
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => 'Votre session a expiré ou vous n\'êtes pas connecté. Reconnectez-vous.',
                    'code' => 'UNAUTHENTICATED',
                ], 401);
            }
        });

        $exceptions->render(function (UnauthorizedException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => 'Vous n\'avez pas les droits nécessaires pour cette action.',
                    'code' => 'FORBIDDEN',
                ], 403);
            }
        });

        // Refus d'une Policy (Gate::authorize) : même réponse que le refus d'une permission.
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => 'Vous n\'avez pas les droits nécessaires pour cette action.',
                    'code' => 'FORBIDDEN',
                ], 403);
            }
        });

        // Route ou ressource inexistante (y compris un identifiant inconnu dans l'adresse).
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => 'La ressource demandée est introuvable.',
                    'code' => 'NOT_FOUND',
                ], 404);
            }
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => 'Cette méthode HTTP n\'est pas autorisée pour cette adresse.',
                    'code' => 'METHOD_NOT_ALLOWED',
                ], 405, $e->getHeaders());
            }
        });

        // Configuration du serveur incomplète (clés, extension PHP, stockage) : le détail technique est
        // journalisé ; l'utilisateur reçoit la raison, sans valeur sensible (ged:diagnostic pour la corriger).
        $exceptions->render(function (ServerConfigurationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => $e->userMessage(),
                    'code' => 'SERVER_CONFIGURATION',
                ], 503);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'message' => 'Trop de requêtes. Patientez une minute avant de réessayer.',
                    'code' => 'TOO_MANY_REQUESTS',
                ], 429, $e->getHeaders());
            }
        });

        // Toute autre erreur (04/12/2026) : message générique, détail complet dans storage/logs.
        // En production, jamais de classe, de chemin, de trace, de requête SQL ni de configuration
        // dans la réponse, même si APP_DEBUG est resté à true par erreur. Le détail n'est montré
        // qu'en développement local avec APP_DEBUG=true.
        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if (! $isApi($request)
                || $e instanceof HttpResponseException
                || $e instanceof AuthenticationException
                || $e instanceof ValidationException
                || (config('app.debug') && ! app()->isProduction())) {
                return null;
            }

            // Audit de sécurité (09/12/2026) : les autres erreurs HTTP (requête trop volumineuse,
            // jeton CSRF expiré, abort...) gardent leur code et leur message rédigé pour
            // l'utilisateur, mais jamais la trace, même si APP_DEBUG est resté à true en production.
            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();

                return response()->json([
                    'message' => $e->getMessage() !== '' && ! in_array($status, [413, 419], true) ? $e->getMessage() : match ($status) {
                        413 => 'Le fichier ou la requête est trop volumineux pour le serveur.',
                        419 => 'Votre session a expiré. Réessayez.',
                        429 => 'Trop de requêtes. Patientez une minute avant de réessayer.',
                        503 => 'Le service est momentanément indisponible. Réessayez dans quelques instants.',
                        default => 'La requête n\'a pas pu aboutir.',
                    },
                    'code' => $status === 419 ? 'CSRF_TOKEN_MISMATCH' : 'HTTP_'.$status,
                ], $status, $e->getHeaders());
            }

            return response()->json([
                'message' => 'Une erreur est survenue sur le serveur. Veuillez réessayer ; si le problème persiste, contactez l\'administrateur.',
                'code' => 'SERVER_ERROR',
            ], 500);
        });
    })->create();
