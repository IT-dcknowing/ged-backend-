<?php

namespace Tests\Feature\Security;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Exceptions\ServerConfigurationException;
use App\Models\Department;
use App\Services\Documents\Crypto\EnvKeyProvider;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Corrections de sécurité et de robustesse du 04/12/2026 : erreurs du serveur sans détail technique,
 * requêtes annulées sur une erreur 500, CORS restreint, clé d'index tolérante aux erreurs de copie,
 * habilitations.
 */
class ServerHardeningTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_an_unexpected_error_never_reveals_technical_details_in_production(): void
    {
        $department = new Department(['code' => 'PANNE', 'name' => 'Avant la panne', 'is_active' => true]);
        $department->forceFill(['company_id' => $this->defaultCompanyId()])->save();

        Route::middleware('api')->post('/api/v1/__test-crash', function () use ($department) {
            Department::withoutGlobalScopes()->whereKey($department->id)->update(['name' => 'Modifié avant la panne']);

            throw new RuntimeException('Erreur SQL dans /home/serveur/app/Secret.php avec GED_DOCUMENT_INDEX_KEY');
        });
        $this->app['env'] = 'production';
        config(['app.debug' => true]);
        Exceptions::fake();

        $response = $this->withoutMiddleware(ValidateCsrfToken::class)->postJson('/api/v1/__test-crash')->assertStatus(500)
            ->assertJsonPath('code', 'SERVER_ERROR')
            ->assertJsonPath('message', 'Une erreur est survenue sur le serveur. Veuillez réessayer ; si le problème persiste, contactez l\'administrateur.');
        $this->app['env'] = 'testing';

        foreach (['Secret.php', '/home/', 'GED_DOCUMENT', 'RuntimeException', 'trace', 'file', 'line'] as $leak) {
            $this->assertStringNotContainsString($leak, $response->getContent());
        }
        // Le détail technique reste dans les journaux internes (série 2, point 18).
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'Secret.php'));
        // L'écriture faite avant la panne est annulée avec la requête.
        $this->assertSame('Avant la panne', $department->fresh()->name);
    }

    public function test_a_refused_request_keeps_its_writes(): void
    {
        Route::middleware('api')->post('/api/v1/__test-refus', function () {
            DB::table('login_lockouts')->insert(['email_hash' => str_repeat('a', 64), 'failed_attempts' => 1, 'updated_at' => now()]);

            return response()->json(['message' => 'Refusé'], 422);
        });

        $this->postJson('/api/v1/__test-refus')->assertUnprocessable();
        $this->assertSame(1, DB::table('login_lockouts')->count());
    }

    public function test_the_index_key_tolerates_common_copy_mistakes_without_changing_a_valid_key(): void
    {
        $bytes = random_bytes(32);
        $base64 = base64_encode($bytes);

        foreach ([$base64, 'index:'.$base64, 'base64:'.$base64, '"'.$base64.'"', ' '.$base64.' ', strtr($base64, '+/', '-_')] as $value) {
            config(['documents.index_key' => $value]);
            $this->assertSame($bytes, (new EnvKeyProvider)->indexKey(), $value);
        }

        foreach (['' => 'vide', substr($base64, 0, 20) => 'octets au lieu de 32', 'clé*invalide' => 'pas du base64'] as $value => $problem) {
            config(['documents.index_key' => $value]);
            try {
                (new EnvKeyProvider)->indexKey();
                $this->fail('Clé invalide acceptée : '.$value);
            } catch (ServerConfigurationException $e) {
                $this->assertStringContainsString($problem, $e->getMessage());
                $this->assertStringNotContainsString('GED_DOCUMENT', $e->userMessage());
            }
        }
    }

    public function test_cors_only_answers_the_configured_frontend_with_credentials(): void
    {
        config(['cors.allowed_origins' => ['https://ged.exemple.ci']]);

        $this->call('OPTIONS', '/api/v1/admin/users/12/permissions', server: [
            'HTTP_ORIGIN' => 'https://ged.exemple.ci',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PUT',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token',
        ])->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://ged.exemple.ci')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $response = $this->call('OPTIONS', '/api/v1/admin/users/12/permissions', server: [
            'HTTP_ORIGIN' => 'https://pirate.exemple',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PUT',
        ]);
        // Le navigateur n'accepte la réponse que si l'origine renvoyée est la sienne : jamais « * » ni l'origine inconnue.
        $this->assertNotContains($response->headers->get('Access-Control-Allow-Origin'), ['*', 'https://pirate.exemple']);
    }

    public function test_user_permissions_cannot_be_self_granted_and_survive_a_stale_permissions_table(): void
    {
        $admin = $this->makeUser(RoleName::CompanyAdmin);
        $director = $this->makeUser(RoleName::Director);

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$admin->id}/permissions", ['permissions' => [PermissionName::SpaceDirection->value]])
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'vos propres habilitations']);

        // Base non mise à jour après un déploiement : la permission manque dans la table.
        Permission::query()->where('name', PermissionName::ArchivesPropose->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$director->id}/permissions", ['permissions' => [PermissionName::ArchivesPropose->value]])
            ->assertOk()->assertJsonPath('data.extra_permissions', [PermissionName::ArchivesPropose->value]);
    }
}
