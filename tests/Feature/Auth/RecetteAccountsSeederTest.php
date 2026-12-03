<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleName;
use App\Models\AccessGrant;
use App\Models\User;
use Database\Seeders\RecetteAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Comptes de recette (docs/recette/Acces-recette-GED.xlsx, hors Git) : un par rôle, cabinet et entreprise.
 */
class RecetteAccountsSeederTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_every_documented_account_can_log_in_with_its_role(): void
    {
        $this->seed(RecetteAccountsSeeder::class);

        $accounts = User::query()->withoutGlobalScopes()->where('email', 'like', '%@'.RecetteAccountsSeeder::DOMAIN)->get();
        $this->assertCount(1 + 2 * count(RecetteAccountsSeeder::ROLES), $accounts);

        foreach (['cab' => 'Cab', 'ent' => 'Ent'] as $prefix => $suffix) {
            foreach (RecetteAccountsSeeder::ROLES as [$local, $role, $word]) {
                $email = "{$local}.{$prefix}@".RecetteAccountsSeeder::DOMAIN;
                $this->attemptLogin($email, "Recette{$word}{$suffix}2026")->assertOk();
                $this->assertSame($role, User::query()->withoutGlobalScopes()->where('email', $email)->sole()->roleName());
                $this->postJson('/api/v1/auth/logout');
                $this->nextRequest();
            }
        }

        $this->attemptLogin(...RecetteAccountsSeeder::PLATFORM)->assertOk();
    }

    public function test_nominative_profiles_receive_an_access_and_a_rerun_restores_passwords(): void
    {
        $this->seed(RecetteAccountsSeeder::class);
        $intern = User::query()->withoutGlobalScopes()->where('email', 'stagiaire.cab@recette.test')->sole();
        $this->assertSame(1, AccessGrant::withoutGlobalScopes()->where('user_id', $intern->id)->count());

        $intern->forceFill(['password' => 'Modifie2026xx', 'is_active' => false, 'must_change_password' => true])->save();
        $this->seed(RecetteAccountsSeeder::class);

        $this->attemptLogin('stagiaire.cab@recette.test', 'RecetteStagiaireCab2026')->assertOk();
        $this->assertSame(1, AccessGrant::withoutGlobalScopes()->where('user_id', $intern->id)->count());
        $this->assertSame(RoleName::Intern, $intern->fresh()->roleName());
    }

    public function test_it_refuses_production(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->app['env'] = $environment;

            try {
                (new RecetteAccountsSeeder)->setContainer($this->app)->__invoke();
                $this->fail("Le seeder aurait dû refuser l'environnement {$environment}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('local', $e->getMessage());
            }
        }

        $this->assertSame(0, User::query()->withoutGlobalScopes()->where('email', 'like', '%@'.RecetteAccountsSeeder::DOMAIN)->count());
    }
}
