<?php

namespace Tests\Feature\Dashboard;

use App\Enums\RoleName;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\Exercise;
use App\Services\Organisation\ExerciseService;
use App\Services\Organisation\FolderService;
use App\Services\Security\LoginLockoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Étape E : tableau de bord limité au périmètre du compte, sans valeur inventée.
 */
class DashboardTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    private Department $compta;

    private Department $fiscal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();

        $this->compta = Department::create(['code' => 'DEP-01', 'name' => 'Comptabilité', 'is_active' => true]);
        $this->fiscal = Department::create(['code' => 'DEP-02', 'name' => 'Fiscalité', 'is_active' => true]);
        app(FolderService::class)->ensureReferenceTree();

        $a = $this->client('CLI-0001', $this->compta);
        $this->client('CLI-0002', $this->compta);
        $c = $this->client('CLI-0003', $this->fiscal);

        $year = (int) now()->year;
        app(ExerciseService::class)->open($a, $year, null);
        app(ExerciseService::class)->open($c, $year - 1, null)->forceFill(['statut' => Exercise::STATUT_CLOTURE])->save();
    }

    private function client(string $code, Department $department): Client
    {
        $client = Client::create(['code' => $code, 'name' => 'CLIENT '.$code, 'is_active' => true]);
        $client->departments()->attach($department->id);
        app(FolderService::class)->createForClient($client);

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    private function kpis(array $data): array
    {
        return collect($data['kpis'])->pluck('value', 'key')->all();
    }

    public function test_a_company_wide_account_sees_every_client_and_exercise(): void
    {
        $data = $this->actingAs($this->makeUser(RoleName::Director))->getJson('/api/v1/dashboard')->assertOk()->json('data');

        $this->assertSame('company', $data['scope']);
        $kpis = $this->kpis($data);
        $this->assertSame(3, $kpis['clients']);
        $this->assertSame(1, $kpis['active_exercises']);
        $this->assertSame(1, $kpis['closed_exercises']);
        // Indicateurs documentaires réels (aucun document dans ce jeu de données).
        $this->assertSame(0, $kpis['documents']);
        $this->assertSame(0, $kpis['pending']);
        $this->assertSame(0, $kpis['rejected']);

        $departments = collect($data['departments'])->pluck('clients', 'code');
        $this->assertSame(2, $departments['DEP-01']);
        $this->assertSame(1, $departments['DEP-02']);
    }

    public function test_a_department_account_only_counts_its_department(): void
    {
        $user = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $data = $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk()->json('data');

        $kpis = $this->kpis($data);
        $this->assertSame(2, $kpis['clients']);
        $this->assertSame(1, $kpis['active_exercises']);
        $this->assertSame(0, $kpis['closed_exercises']);
        // Seul son département est listé (04/12/2026) : les autres ne sont plus nommés.
        $this->assertSame(['DEP-01'], collect($data['departments'])->pluck('code')->all());
        // Pas de journal sans la permission journal.view.
        $this->assertNull($data['activity']);
    }

    public function test_alerts_follow_permissions(): void
    {
        $this->makeUser(RoleName::Auditor, ['is_active' => false]);
        $locked = $this->makeUser(RoleName::Collaborator, ['email' => 'verrouille@exemple.test']);
        foreach (range(1, LoginLockoutService::MAX_ATTEMPTS) as $attempt) {
            app(LoginLockoutService::class)->recordFailure($locked->email);
        }
        $admin = $this->makeUser(RoleName::CompanyAdmin);

        $data = $this->actingAs($admin)->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $messages = collect($data['alerts'])->pluck('message')->implode(' | ');

        $this->assertStringContainsString('2 client(s) actif(s) sans exercice '.now()->year, $messages);
        $this->assertStringContainsString('1 compte(s) désactivé(s)', $messages);
        $this->assertStringContainsString('1 compte(s) verrouillé(s)', $messages);
        $this->assertIsArray($data['activity']);

        $collaborator = $this->makeUser(RoleName::Collaborator, ['department_id' => $this->compta->id]);
        $alerts = $this->actingAs($collaborator)->getJson('/api/v1/dashboard')->json('data.alerts');
        $this->assertStringNotContainsString('désactivé', collect($alerts)->pluck('message')->implode(' '));
    }

    public function test_a_company_account_never_sees_another_company(): void
    {
        $other = Company::create(['name' => 'AUTRE', 'slug' => 'autre', 'code' => 'AUT', 'is_active' => true]);
        $foreign = $this->makeUser(RoleName::Director, ['company_id' => $other->id]);

        $kpis = $this->kpis($this->actingAs($foreign)->getJson('/api/v1/dashboard')->assertOk()->json('data'));
        $this->assertSame(0, $kpis['clients']);
        $this->assertSame(0, $kpis['active_exercises']);
    }

    public function test_the_platform_account_sees_companies_and_accounts_only(): void
    {
        Company::create(['name' => 'SANS ADMIN', 'slug' => 'sans-admin', 'code' => 'SAD', 'is_active' => true]);
        $this->makeUser(RoleName::CompanyAdmin);

        $data = $this->actingAs($this->makeUser(RoleName::SuperAdmin))->getJson('/api/v1/dashboard')->assertOk()->json('data');

        $this->assertSame('platform', $data['scope']);
        $kpis = $this->kpis($data);
        $this->assertSame(2, $kpis['companies']);
        $this->assertArrayNotHasKey('clients', $kpis);
        $this->assertStringContainsString("La compagnie SANS ADMIN n'a aucun administrateur actif.", collect($data['alerts'])->pluck('message')->implode(' '));
    }

    public function test_the_dashboard_requires_authentication(): void
    {
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
    }
}
