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

        foreach (RecetteAccountsSeeder::ORGANISATIONS as [$suffix, $orgWord]) {
            foreach (RecetteAccountsSeeder::ROLES as [$local, $role, $word]) {
                $email = "{$local}.{$suffix}@".RecetteAccountsSeeder::DOMAIN;
                $this->assertStringNotContainsString('.test', $email);
                $this->attemptLogin($email, "Recette{$word}{$orgWord}2026")->assertOk();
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
        $intern = User::query()->withoutGlobalScopes()->where('email', 'stagiaire.cabinet@recette.dc-knowing.com')->sole();
        $this->assertSame(1, AccessGrant::withoutGlobalScopes()->where('user_id', $intern->id)->count());

        $intern->forceFill(['password' => 'Modifie2026xx', 'is_active' => false, 'must_change_password' => true])->save();
        $this->seed(RecetteAccountsSeeder::class);

        $this->attemptLogin('stagiaire.cabinet@recette.dc-knowing.com', 'RecetteStagiaireCabinet2026')->assertOk();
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

    public function test_former_recette_test_accounts_are_renamed_not_duplicated(): void
    {
        $former = User::factory()->create(['email' => 'auditeur.ent@recette.test', 'company_id' => null]);

        $this->seed(RecetteAccountsSeeder::class);

        $this->assertSame('auditeur.entreprise@recette.dc-knowing.com', $former->fresh()->email);
        $this->assertSame(0, User::query()->withoutGlobalScopes()->where('email', 'like', '%.test')->where('email', 'like', '%recette%')->count());
    }
}
