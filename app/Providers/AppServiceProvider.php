<?php

namespace App\Providers;

use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\Documents\Crypto\KeyProvider;
use App\Services\Documents\Processing\ClamAvScanner;
use App\Services\Documents\Processing\VirusScanner;
use App\Services\Security\CompanyRoleService;
use App\Session\LazyDatabaseSessionHandler;
use App\Support\AccessCache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Chiffrement des documents : fournisseur de clés interchangeable (config/documents.php).
        $this->app->bind(KeyProvider::class, fn ($app) => $app->make(config('documents.key_provider')));
        // Antivirus (étape 3, décision T1) : ClamAV par le démon clamd, remplaçable dans les tests.
        $this->app->bind(VirusScanner::class, ClamAvScanner::class);
        // Droits des groupes propres à chaque organisation (02/12/2026) : lus une fois, oubliés à chaque modification.
        $this->app->singleton(CompanyRoleService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Politique de mot de passe (règles C1, C2). La règle complète, avec l'historique (C4),
        // est App\Rules\StrongPassword ; celle-ci sert de valeur par défaut cohérente.
        Password::defaults(fn () => Password::min(StrongPassword::MIN_LENGTH)->max(StrongPassword::MAX_LENGTH)->mixedCase()->numbers());

        $this->configureRateLimiting();

        // Sessions en base sans réécriture à chaque requête (App\Session\LazyDatabaseSessionHandler).
        Session::extend('database', fn ($app) => new LazyDatabaseSessionHandler(
            $app['db']->connection(config('session.connection')),
            (string) config('session.table', 'sessions'),
            (int) config('session.lifetime'),
            $app,
        ));

        // Droits mémorisés pendant une requête (App\Support\AccessCache) : oubliés à sa fin.
        $this->app->terminating(fn () => AccessCache::forget());
        // Droits des groupes adaptés par une organisation : relus à chaque requête et à chaque tâche de file.
        $this->app->terminating(fn () => $this->app->make(CompanyRoleService::class)->forget());
        Queue::before(fn () => $this->app->make(CompanyRoleService::class)->forget());

        // Étape A : un compte de compagnie n'atteint jamais le compte d'une autre compagnie
        // (réponse 404, comme si le compte n'existait pas). Le Super Administrateur atteint tous les comptes.
        Route::bind('user', function (string $value) {
            $actor = Auth::user();

            return User::query()
                ->whereKey($value)
                ->when($actor !== null && $actor->company_id !== null, fn ($q) => $q->where('company_id', $actor->company_id))
                ->firstOrFail();
        });
    }

    /**
     * Limites par route, chacune avec son propre compteur : des tentatives de connexion
     * ne doivent pas bloquer la demande de réinitialisation, et inversement.
     * Le verrouillage par adresse e-mail (règle A5) est géré à part par LoginLockoutService.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by('login|'.$request->ip()));

        RateLimiter::for('password-forgot', fn (Request $request) => Limit::perMinute(5)->by('forgot|'.$request->ip()));

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(10)->by('reset|'.$request->ip()));

        RateLimiter::for('password-update', fn (Request $request) => Limit::perMinute(5)
            ->by('password-update|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Invitations (08/12/2026) : renvois limités par administrateur, en plus du délai par compte.
        RateLimiter::for('invitations', fn (Request $request) => Limit::perMinute(10)
            ->by('invitations|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Coller (08/12/2026) : chaque copie re-chiffre les fichiers ; 20 collages par minute et par compte.
        RateLimiter::for('clipboard', fn (Request $request) => Limit::perMinute(20)
            ->by('clipboard|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Aperçus et téléchargements (choix 6 du 01/12/2026, constat F7) : 120 fichiers par minute
        // et par compte, pour freiner l'aspiration massive de documents.
        RateLimiter::for('document-files', fn (Request $request) => Limit::perMinute(120)
            ->by('document-files|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Recherche documentaire (série 2, point 20) : les extraits déchiffrent du texte, 90 pages
        // de résultats par minute et par compte suffisent à une recherche au fil de la saisie.
        RateLimiter::for('document-search', fn (Request $request) => Limit::perMinute(90)
            ->by('document-search|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Audit de sécurité (09/12/2026) : un compte compromis ou malveillant ne doit pas pouvoir
        // saturer le serveur (disque, processeur, base). Limites larges pour un usage normal.
        // Limite générale de l'API : 600 requêtes par minute et par compte (l'interface en envoie
        // une dizaine par écran), 120 par adresse IP sans session.
        RateLimiter::for('api', fn (Request $request) => $request->user()
            ? Limit::perMinute(600)->by('api|user|'.$request->user()->getAuthIdentifier())
            : Limit::perMinute(120)->by('api|ip|'.$request->ip()));

        // Dépôts et nouvelles versions : chiffrement et analyse de chaque fichier (jusqu'à 20 par envoi).
        RateLimiter::for('document-upload', fn (Request $request) => Limit::perMinute(30)
            ->by('document-upload|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Recherche de l'en-tête, lancée au fil de la saisie.
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(120)
            ->by('search|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Actions groupées (corbeille, déplacement, soumission, préparation d'archive ZIP).
        RateLimiter::for('bulk', fn (Request $request) => Limit::perMinute(30)
            ->by('bulk|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Exports (journal d'activité en CSV).
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(10)
            ->by('exports|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
