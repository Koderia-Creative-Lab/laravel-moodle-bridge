<?php

namespace KoderiaCreativeLab\MoodleBridge\Tests;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Http;
use KoderiaCreativeLab\MoodleBridge\Console\Commands\MoodleInstallCommand;
use KoderiaCreativeLab\MoodleBridge\Console\Commands\MoodleSetupCommand;
use KoderiaCreativeLab\MoodleBridge\MoodleBridgeServiceProvider;
use KoderiaCreativeLab\MoodleBridge\Services\MoodleService;
use Orchestra\Testbench\TestCase;

class MoodleServiceTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MoodleBridgeServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('moodle.url', 'https://lms.example.com');
        $app['config']->set('moodle.token', 'test-token');
    }

    public function test_get_site_info_and_cohort_and_grades(): void
    {
        Http::fakeSequence()
            ->push(['sitename' => 'TAU LMS', 'release' => '4.3'], 200)
            ->push(['cohorts' => []], 200)
            ->push([['id' => 12, 'name' => 'Cohort 1']], 200)
            ->push(null, 200)
            ->push(['usergrades' => [['userid' => 5, 'gradeitems' => []]]], 200);

        $service = $this->app->make(MoodleService::class);

        $info = $service->getSiteInfo();
        $this->assertSame('TAU LMS', $info['sitename']);

        $cohortId = $service->getOrCreateCohort('Cohort 1', 'COHORT-1');
        $this->assertSame(12, $cohortId);
        $this->assertTrue($service->assignStudentToCohort(5, 12));

        $grades = $service->getCourseGrades(101, 5);
        $this->assertArrayHasKey('usergrades', $grades);
    }

    public function test_build_provision_script_contains_required_moodle_config_and_functions(): void
    {
        $command = new MoodleSetupCommand();
        $script = $command->buildProvisionScript(
            '/var/www/html/moodle',
            'Laravel Portal Bridge',
            'admin',
            ['core_course_create_courses', 'core_cohort_create_cohorts']
        );

        $this->assertStringContainsString("define('CLI_SCRIPT', true);", $script);
        $this->assertStringContainsString("set_config('enablewebservices', 1);", $script);
        $this->assertStringContainsString("core_course_create_courses", $script);
        $this->assertStringContainsString("core_cohort_create_cohorts", $script);
        $this->assertStringContainsString("external_tokens", $script);
        $this->assertStringContainsString("auth_userkey", $script);
    }

    public function test_install_command_resolves_model_tables_and_builds_migration(): void
    {
        $command = new MoodleInstallCommand();

        $userTables         = $command->resolveModelTables('Student, Staff');
        $courseTables       = $command->resolveModelTables('CoursePerProgrammePerAcademicSession');
        $registrationTables = $command->resolveModelTables('CourseRegistration');

        $this->assertSame(['students', 'staff'], $userTables);
        $this->assertSame(['course_per_programme_per_academic_sessions'], $courseTables);
        $this->assertSame(['course_registrations'], $registrationTables);

        $migration = $command->buildMigrationStub($userTables, $courseTables, $registrationTables);
        $this->assertStringContainsString('moodle_department_level_mappings', $migration);
        $this->assertStringContainsString('moodle_user_id', $migration);
        $this->assertStringContainsString('moodle_user_key', $migration);
        $this->assertStringContainsString('moodle_key_expires_at', $migration);
        $this->assertStringContainsString('moodle_course_id', $migration);
        $this->assertStringContainsString('moodle_enrolled_at', $migration);
    }

    public function test_oauth2_sso_flow_and_url_generation(): void
    {
        config()->set('moodle.sso_driver', 'oauth2');
        config()->set('moodle.oauth.issuer_id', '3');
        config()->set('moodle.oauth.client_id', 'client-123');
        config()->set('moodle.oauth.client_secret', 'secret-456');

        $user = new class extends Authenticatable {
            public int $id = 10;
            public int $moodle_user_id = 55;
            public string $matric_number = 'TAU/CDEL/26/001';
            public string $email = 'ada@tau.edu.ng';
            public string $firstname = 'Ada';
            public string $lastname = 'Okafor';
            public function getKey() { return $this->id; }
        };

        $service = $this->app->make(MoodleService::class);
        $ssoUrl  = $service->generateMoodleSsoUrl($user);
        $this->assertStringContainsString('/auth/oauth2/login.php?id=3', $ssoUrl);

        $authResponse = $this->actingAs($user)->get('/oauth/moodle/authorize?' . http_build_query([
            'client_id'    => 'client-123',
            'redirect_uri' => 'https://lms.example.com/admin/oauth2callback.php',
            'state'        => 'xyz',
        ]));
        $authResponse->assertRedirect();
        parse_str((string) parse_url($authResponse->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code']);
        $this->assertSame('xyz', $query['state']);

        $tokenResponse = $this->post('/oauth/moodle/token', [
            'client_id'     => 'client-123',
            'client_secret' => 'secret-456',
            'code'          => $query['code'],
        ]);
        $tokenResponse->assertOk()->assertJsonStructure(['access_token', 'token_type', 'expires_in']);
        $accessToken = $tokenResponse->json('access_token');

        $userInfoResponse = $this->withHeaders([
            'Authorization' => "Bearer {$accessToken}",
        ])->get('/oauth/moodle/userinfo');

        $userInfoResponse->assertOk()->assertJson([
            'sub'       => '55',
            'username'  => 'TAU/CDEL/26/001',
            'email'     => 'ada@tau.edu.ng',
            'firstname' => 'Ada',
            'lastname'  => 'Okafor',
        ]);
    }
}
