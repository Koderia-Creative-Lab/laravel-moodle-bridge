# Laravel Moodle Bridge

A Laravel package for integrating Moodle LMS (REST API, Cohort sync, Course tree provisioning, User management, Grades, and `auth_userkey` SSO), including an interactive SSH setup command that configures Moodle automatically.

## Installation & Model Migrations

```bash
composer require koderia-creative-lab/laravel-moodle-bridge
php artisan moodle:install
```

`moodle:install` publishes `config/moodle.php`, asks for your Moodle user model(s) (e.g. `Student,Staff`) and course/offering model (e.g. `CoursePerProgrammePerAcademicSession`), generates an additive migration (`moodle_department_level_mappings`, `moodle_user_id`, `moodle_user_key`, `moodle_key_expires_at`, `moodle_course_id`), and runs `php artisan migrate`.

## Automated Moodle Server Setup (via SSH)

Run the setup command and enter your Moodle SSH credentials and Moodle webroot path:

```bash
php artisan moodle:setup
```

The command connects over SSH (`phpseclib`), enables Web Services & the REST protocol, creates the External Service, registers all required `wsfunction`s, generates an API token, configures `auth_userkey` SSO (if installed), updates `.env` (`LMS_URL`, `LMS_TOKEN`), and verifies the connection.

You can test the connection anytime with:

```bash
php artisan moodle:test
```

## Usage

```php
use KoderiaCreativeLab\MoodleBridge\Facades\Moodle;

// Provision user (returns existing Moodle user ID if already present)
$moodleUserId = Moodle::createUser([
    'username'  => 'tau_std_001',
    'password'  => 'Secret123!',
    'firstname' => 'Ada',
    'lastname'  => 'Okafor',
    'email'     => 'ada@tau.edu.ng',
]);

// Create or fetch cohort and assign student
$moodleCohortId = Moodle::getOrCreateCohort('Cohort 1', 'COHORT-1');
Moodle::assignStudentToCohort($moodleUserId, $moodleCohortId);

// Provision category tree + course (supports Session or Cohort)
$moodleCourseId = Moodle::provisionCourseTree($programme, $levelId, '200 Level', '2025/2026', $course, 1, $bridgeId, $cohort);

// Enroll / Unenroll / Fetch Grades / SSO
Moodle::enrollUser($moodleUserId, $moodleCourseId, 5);
Moodle::unenrollUser($moodleUserId, $moodleCourseId);
$grades = Moodle::getCourseGrades($moodleCourseId, $moodleUserId);
$ssoUrl = Moodle::generateMoodleSsoUrl($student);
```

### Automatic Course Registration Enrollment & Unenrollment

Add the `SyncsMoodleEnrollment` trait to your `CourseRegistration` model to automatically enroll on `created` and unenroll on `deleted`:

```php
use KoderiaCreativeLab\MoodleBridge\Traits\SyncsMoodleEnrollment;

class CourseRegistration extends Model
{
    use SyncsMoodleEnrollment;
}
```

### OAuth 2 SSO (Recommended — Built into Moodle Core)

The package includes a built-in OAuth 2 Identity Provider so students and staff can sign in to Moodle seamlessly without installing any third-party Moodle plugins (`auth_oauth2` is built into Moodle):

1. **Automated Setup**: Run `php artisan moodle:setup`. It enables `oauth2` on Moodle, creates the OAuth 2 Issuer, registers the endpoints (`authorize`, `token`, `userinfo`) and field mappings, and writes these `.env` keys for you:
   ```env
   MOODLE_SSO_DRIVER=oauth2
   MOODLE_OAUTH_ISSUER_ID=1
   MOODLE_OAUTH_CLIENT_ID=...
   MOODLE_OAUTH_CLIENT_SECRET=...
   ```
2. **Exposed Laravel Endpoints** (auto-registered by `MoodleBridgeServiceProvider`):
   * `GET /oauth/moodle/authorize`
   * `POST /oauth/moodle/token`
   * `GET /oauth/moodle/userinfo`
3. **Redirecting Users to Moodle**:
   ```php
   return redirect()->away(Moodle::generateMoodleSsoUrl($user));
   ```
   When `MOODLE_SSO_DRIVER=oauth2` and `MOODLE_OAUTH_ISSUER_ID` is set, this redirects to `<LMS_URL>/auth/oauth2/login.php?id=<issuer_id>`. To use the legacy `auth_userkey` plugin instead, set `MOODLE_SSO_DRIVER=userkey`.

## License

MIT
