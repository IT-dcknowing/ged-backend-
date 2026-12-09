<?php

namespace Tests\Feature\Performance;

use App\Http\Middleware\SingleTransactionWrites;
use App\Session\LazyDatabaseSessionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Sessions en base sans réécriture inutile (optimisation du 01/12/2026) : la ligne n'est réécrite
 * que si le contenu change ou si la dernière activité date de plus d'une minute.
 */
class LazySessionHandlerTest extends TestCase
{
    use RefreshDatabase;

    private function handler(): LazyDatabaseSessionHandler
    {
        return new LazyDatabaseSessionHandler(DB::connection(), 'sessions', 60, $this->app);
    }

    private function writes(callable $callback): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count) {
            if (preg_match('/^(insert|update)/i', $query->sql)) {
                $count++;
            }
        });
        $callback();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $count;
    }

    public function test_an_unchanged_session_is_not_rewritten_within_a_minute(): void
    {
        $this->travelTo(now()->startOfMinute());
        $first = $this->handler();
        $this->assertSame('', $first->read('abc'));
        $this->assertSame(1, $this->writes(fn () => $first->write('abc', 'contenu')));

        // Requête suivante : même contenu, quelques secondes plus tard : aucune écriture.
        $this->travel(20)->seconds();
        $next = $this->handler();
        $this->assertSame('contenu', $next->read('abc'));
        $this->assertSame(0, $this->writes(fn () => $next->write('abc', 'contenu')));

        // Contenu modifié : écriture immédiate.
        $changed = $this->handler();
        $changed->read('abc');
        $this->assertSame(1, $this->writes(fn () => $changed->write('abc', 'nouveau contenu')));
        $this->assertSame('nouveau contenu', base64_decode(DB::table('sessions')->where('id', 'abc')->value('payload')));

        // Plus d'une minute sans écriture : la dernière activité est rafraîchie.
        $this->travel(61)->seconds();
        $later = $this->handler();
        $later->read('abc');
        $this->assertSame(1, $this->writes(fn () => $later->write('abc', 'nouveau contenu')));
        $this->assertSame(now()->getTimestamp(), (int) DB::table('sessions')->where('id', 'abc')->value('last_activity'));
    }

    public function test_an_expired_or_destroyed_session_is_never_revived_silently(): void
    {
        $this->travelTo(now()->startOfMinute());
        $handler = $this->handler();
        $handler->read('xyz');
        $handler->write('xyz', 'contenu');

        $handler->destroy('xyz');
        $this->assertSame(0, DB::table('sessions')->where('id', 'xyz')->count());

        // Session expirée (plus de 60 minutes) : lue vide.
        $handler->write('old', 'ancien');
        $this->travel(61)->minutes();
        $this->assertSame('', $this->handler()->read('old'));
    }

    /**
     * Garde : même si la configuration locale est mise en cache (php artisan config:cache, utile
     * sous Apache pour Windows), les tests utilisent leur base SQLite en mémoire, jamais MySQL.
     */
    public function test_tests_never_use_a_cached_configuration(): void
    {
        $this->assertFalse($this->app->make('config_loaded_from_cache'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_api_write_routes_run_in_a_single_transaction(): void
    {
        foreach (['api.v1.documents.store', 'api.v1.documents.update', 'api.v1.auth.login'] as $name) {
            $this->assertContains(
                SingleTransactionWrites::class,
                app('router')->gatherRouteMiddleware(Route::getRoutes()->getByName($name)),
                $name,
            );
        }
    }

    public function test_the_application_uses_the_lazy_handler_for_database_sessions(): void
    {
        $this->assertInstanceOf(LazyDatabaseSessionHandler::class, $this->app['session']->driver('database')->getHandler());
    }
}
