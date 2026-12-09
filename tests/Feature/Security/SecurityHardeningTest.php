<?php

namespace Tests\Feature\Security;

use App\Services\Documents\Processing\ExternalTools;
use App\Services\Security\LoginLockoutService;
use App\Services\Security\LoginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Audit de sécurité du 09/12/2026, lot 2 : en-têtes de sécurité, limites de débit, verrouillage
 * par adresse e-mail et IP, erreurs sans détail technique, garde-fous de l'OCR.
 */
class SecurityHardeningTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_api_responses_carry_security_headers(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'));
        // HSTS seulement en HTTPS : jamais sur un poste de développement en HTTP.
        $response->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/up')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_sensitive_routes_are_rate_limited(): void
    {
        $middleware = fn (string $name) => Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [];

        $this->assertContains('throttle:api', $middleware('api.v1.documents.store'));
        $this->assertContains('throttle:document-upload', $middleware('api.v1.documents.store'));
        $this->assertContains('throttle:document-upload', $middleware('api.v1.documents.versions.store'));
    }

    public function test_failures_from_one_ip_do_not_lock_the_account_for_other_ips(): void
    {
        $this->makeUser(attributes: ['email' => 'f.bamba@exemple.test']);

        // Un tiers se trompe 5 fois depuis son poste : il est bloqué, lui.
        for ($i = 1; $i <= LoginLockoutService::MAX_ATTEMPTS; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->attemptLogin('f.bamba@exemple.test', 'Mauvais2026x');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->attemptLogin('f.bamba@exemple.test')
            ->assertJsonValidationErrors(['email' => 'bloquée pendant 15 minutes']);

        // Le titulaire du compte, depuis son propre poste, se connecte normalement.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->attemptLogin('f.bamba@exemple.test')->assertOk();
    }

    public function test_a_distributed_attack_ends_up_locking_the_account(): void
    {
        $this->makeUser(attributes: ['email' => 'f.bamba@exemple.test']);

        // 4 échecs par IP (sous le seuil par poste), sur 5 IP : 20 échecs au total.
        for ($ip = 1; $ip <= 5; $ip++) {
            for ($i = 1; $i <= 4; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$ip}"])->attemptLogin('f.bamba@exemple.test', 'Mauvais2026x');
            }
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->attemptLogin('f.bamba@exemple.test')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'bloquée pendant 15 minutes']);
        $this->assertGuest();
    }

    public function test_the_administrator_sees_and_lifts_a_lock_set_from_any_ip(): void
    {
        $lockouts = app(LoginLockoutService::class);
        for ($i = 1; $i <= LoginLockoutService::MAX_ATTEMPTS; $i++) {
            $lockouts->recordFailure('f.bamba@exemple.test', '203.0.113.7');
        }

        $this->assertArrayHasKey('f.bamba@exemple.test', $lockouts->lockedUntilMany(['F.Bamba@exemple.test']));
        $this->assertNotNull($lockouts->lockedUntil('f.bamba@exemple.test', '203.0.113.7'));
        $this->assertNull($lockouts->lockedUntil('f.bamba@exemple.test', '198.51.100.20'));

        $lockouts->clear('f.bamba@exemple.test');

        $this->assertSame([], $lockouts->lockedUntilMany(['f.bamba@exemple.test']));
        $this->assertNull($lockouts->lockedUntil('f.bamba@exemple.test', '203.0.113.7'));
    }

    public function test_unknown_and_existing_addresses_get_the_same_login_answer(): void
    {
        $this->makeUser(attributes: ['email' => 'f.bamba@exemple.test']);

        $known = $this->attemptLogin('f.bamba@exemple.test', 'Mauvais2026x')->json('errors.email.0');
        $unknown = $this->attemptLogin('personne@exemple.test', 'Mauvais2026x')->json('errors.email.0');

        $this->assertSame(LoginService::INVALID_CREDENTIALS, $known);
        $this->assertSame($known, $unknown);
    }

    public function test_http_errors_never_expose_a_trace_in_production_even_with_debug_on(): void
    {
        config(['app.debug' => true]);
        $this->app['env'] = 'production';
        Route::middleware('api')->get('/api/test-erreur/{code}', fn (int $code) => abort($code));
        Route::middleware('api')->get('/api/test-panne', fn () => throw new \LogicException('SELECT * FROM secrets'));

        $tooLarge = $this->getJson('/api/test-erreur/413')->assertStatus(413);
        $this->assertSame('HTTP_413', $tooLarge->json('code'));
        $this->assertSame('Le fichier ou la requête est trop volumineux pour le serveur.', $tooLarge->json('message'));
        $tooLarge->assertJsonMissingPath('trace')->assertJsonMissingPath('exception')->assertJsonMissingPath('file');

        $this->getJson('/api/test-erreur/419')->assertStatus(419)->assertJsonPath('code', 'CSRF_TOKEN_MISMATCH')->assertJsonMissingPath('trace');

        $crash = $this->getJson('/api/test-panne')->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');
        $this->assertStringNotContainsString('secrets', $crash->getContent());
        $crash->assertJsonMissingPath('trace');
    }

    public function test_oversized_images_are_refused_before_ocr(): void
    {
        config(['processing.tesseract.binary' => [PHP_BINARY, '-r', 'echo "texte";']]);
        // En-tête PNG d'une image de 40 000 × 40 000 pixels : quelques octets, 1,6 milliard de pixels.
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 40000, 40000)."\x08\x02\x00\x00\x00".pack('N', 0);

        try {
            app(ExternalTools::class)->ocr($png);
            $this->fail('Une image démesurée ne doit pas être confiée à l\'OCR.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Image trop grande pour l\'OCR.', $e->getMessage());
        }
    }
}
