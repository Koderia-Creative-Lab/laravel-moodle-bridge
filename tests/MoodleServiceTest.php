<?php

namespace KoderiaCreativeLab\MoodleBridge\Tests;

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
}
