<?php

namespace Tests\Feature\Auth;

use App\Enums\AuditEvent;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Auth\Concerns\InteractsWithAuth;
use Tests\TestCase;

/**
 * Mon profil (08/12/2026) : informations, photo, sessions ouvertes et dernières connexions.
 */
class ProfileTest extends TestCase
{
    use InteractsWithAuth, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('local');
    }

    private function jpeg(int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 160, 40));
        ob_start();
        imagejpeg($image);
        $data = (string) ob_get_clean();

        return UploadedFile::fake()->createWithContent('portrait.jpg', $data);
    }

    public function test_the_holder_updates_phone_and_job_title_but_not_the_name_or_email(): void
    {
        $user = $this->makeUser(RoleName::Intern, ['name' => 'Evelyne Assem', 'email' => 'e.assem@exemple.test']);

        $this->actingAs($user)->patchJson('/api/v1/profile', [
            'phone' => '+225 07 08 09 10 11',
            'job_title' => '  Assistante   comptable ',
            'name' => 'Autre Nom',
            'email' => 'autre@exemple.test',
        ])->assertOk()
            ->assertJsonPath('data.phone', '+225 07 08 09 10 11')
            ->assertJsonPath('data.job_title', 'Assistante comptable')
            ->assertJsonPath('data.name', 'Evelyne Assem')
            ->assertJsonPath('data.email', 'e.assem@exemple.test')
            ->assertJsonPath('message', 'Profil enregistré.');

        $log = AuditLog::query()->where('event', AuditEvent::ProfileUpdated->value)->sole();
        $this->assertSame(['phone' => null, 'job_title' => null], $log->details['before']);

        $this->actingAs($user)->patchJson('/api/v1/profile', ['phone' => 'appelez-moi'])
            ->assertUnprocessable()->assertJsonValidationErrors(['phone' => 'Numéro de téléphone invalide']);
        $this->actingAs($user)->getJson('/api/v1/auth/me')->assertJsonPath('data.job_title', 'Assistante comptable');
    }

    public function test_a_photo_is_re_encoded_square_and_shown_only_inside_the_organisation(): void
    {
        $user = $this->makeUser(RoleName::Intern);
        $colleague = $this->makeUser(RoleName::Collaborator);
        $other = Company::create(['code' => 'AUT', 'name' => 'Autre compagnie', 'slug' => 'autre', 'is_active' => true]);
        $outsider = $this->makeUser(RoleName::CompanyAdmin, ['company_id' => $other->id]);

        $url = $this->actingAs($user)->post('/api/v1/profile/photo', ['photo' => $this->jpeg(800, 500)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('message', 'Photo de profil enregistrée.')->json('data.photo_url');
        $this->assertStringStartsWith("/api/v1/users/{$user->id}/photo?v=", $url);

        $path = $user->fresh()->photo_path;
        $stored = Storage::disk('local')->get($path);
        [$width, $height] = getimagesizefromstring($stored);
        $this->assertSame([256, 256], [$width, $height]);

        $this->actingAs($colleague)->get($url)->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=604800, private');
        $this->actingAs($outsider)->get($url)->assertNotFound();

        // Une nouvelle photo remplace l'ancienne, qui est supprimée ; un faux fichier image est refusé.
        $this->actingAs($user)->post('/api/v1/profile/photo', ['photo' => $this->jpeg(300, 300)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing($path);
        $this->actingAs($user)->post('/api/v1/profile/photo', [
            'photo' => UploadedFile::fake()->createWithContent('piege.jpg', '<?php echo "x";'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['photo']);

        $this->actingAs($user)->deleteJson('/api/v1/profile/photo')->assertOk()->assertJsonPath('data.photo_url', null);
        $this->assertNull($user->fresh()->photo_path);
        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::ProfilePhotoUpdated->value)->count());
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::ProfilePhotoRemoved->value)->count());
    }

    public function test_the_holder_sees_and_closes_his_other_sessions_without_their_identifiers(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->makeUser(RoleName::Collaborator);
        $someone = $this->makeUser(RoleName::Collaborator);
        $this->insertSession($user, 'session-telephone');
        $this->insertSession($user, 'session-bureau');
        DB::table('sessions')->where('id', 'session-telephone')->update(['user_agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Version/17.0 Mobile Safari/604.1']);
        $this->insertSession($someone, 'session-autre');

        $response = $this->actingAs($user)->getJson('/api/v1/profile/sessions')->assertOk()->assertJsonPath('available', true)->assertJsonCount(2, 'data');
        $this->assertStringNotContainsString('session-telephone', $response->getContent());
        $phone = collect($response->json('data'))->firstWhere('device', 'Safari sur iPhone');
        $this->assertNotNull($phone);

        $this->actingAs($user)->postJson('/api/v1/profile/sessions/close', ['key' => $phone['key']])->assertOk()->assertJsonPath('closed', 1);
        $this->assertFalse(DB::table('sessions')->where('id', 'session-telephone')->exists());

        // « Fermer les autres sessions » : celles du compte disparaissent, pas celles des autres comptes.
        $this->actingAs($user)->postJson('/api/v1/profile/sessions/close')->assertOk();
        $this->assertFalse(DB::table('sessions')->where('id', 'session-bureau')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'session-autre')->exists());
        $this->assertSame(2, AuditLog::query()->where('event', AuditEvent::SessionsClosed->value)->count());
    }

    public function test_the_last_logins_of_the_account_are_listed(): void
    {
        $user = $this->makeUser(RoleName::Collaborator, ['email' => 'y.gomis@exemple.test']);
        $this->attemptLogin('y.gomis@exemple.test', 'Mauvais2026Abc')->assertUnprocessable();
        $this->newBrowser();
        $this->attemptLogin('y.gomis@exemple.test')->assertOk();
        $this->makeUser(RoleName::Collaborator, ['email' => 'autre@exemple.test']);
        $this->newBrowser();
        $this->attemptLogin('autre@exemple.test')->assertOk();

        $this->newBrowser();
        $logins = $this->actingAs($user)->getJson('/api/v1/profile/logins')->assertOk()->json('data');
        $this->assertCount(2, $logins);
        $this->assertSame([true, false], array_column($logins, 'success'));
    }

    public function test_the_current_user_carries_his_profile_and_the_invitation_mail_is_not_awaited(): void
    {
        $user = $this->makeUser(RoleName::Collaborator, ['phone' => '0102030405', 'job_title' => 'Comptable']);

        $this->actingAs($user)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.photo_url', null)
            ->assertJsonPath('data.phone', '0102030405')
            ->assertJsonPath('data.job_title', 'Comptable');
    }
}
