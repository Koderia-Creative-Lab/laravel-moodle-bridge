<?php

namespace KoderiaCreativeLab\MoodleBridge\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use KoderiaCreativeLab\MoodleBridge\Models\MoodleDepartmentLevelMapping;

class MoodleService
{
    protected string $baseUrl;
    protected string $rootUrl;
    protected string $token;
    protected int $timeout;
    protected bool $verifySsl;

    public function __construct(?string $url = null, ?string $token = null)
    {
        $this->rootUrl   = rtrim((string) ($url ?? config('moodle.url', config('services.moodle.url', ''))), '/');
        $this->baseUrl   = $this->rootUrl . '/webservice/rest/server.php';
        $this->token     = (string) ($token ?? config('moodle.token', config('services.moodle.token', '')));
        $this->timeout   = (int) config('moodle.timeout', 30);
        $this->verifySsl = (bool) config('moodle.verify_ssl', false);
    }

    /**
     * Send a form-encoded REST request to Moodle and return decoded JSON or null on failure.
     */
    protected function request(string $wsfunction, array $params = []): ?array
    {
        try {
            $http = Http::timeout($this->timeout)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0'])
                ->withOptions([
                    'version' => 1.1,
                    'curl'    => [
                        CURLOPT_SSLVERSION  => CURL_SSLVERSION_TLSv1_2,
                        CURLOPT_TCP_NODELAY => 1,
                        CURLOPT_BUFFERSIZE  => 64000,
                    ],
                ])
                ->asForm();

            if (!$this->verifySsl) {
                $http = $http->withoutVerifying();
            }

            $response = $http->post($this->baseUrl, array_merge([
                'wstoken'            => $this->token,
                'wsfunction'         => $wsfunction,
                'moodlewsrestformat' => 'json',
            ], $params));

            $data = $response->json();

            if (!$response->successful() || (is_array($data) && isset($data['exception']))) {
                Log::error("Moodle API Error [{$wsfunction}]", [
                    'status'   => $response->status(),
                    'response' => $data ?? $response->body(),
                ]);
                return null;
            }

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            Log::error("Moodle API Exception [{$wsfunction}]: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Verify connection and fetch site metadata from Moodle.
     */
    public function getSiteInfo(): ?array
    {
        return $this->request('core_webservice_get_site_info');
    }

    /**
     * Look up a Moodle category by idnumber (or numeric ID fallback), or create it if missing.
     */
    public function getOrCreateCategory(string $name, int $parentId, string|int $idNumber): array|false
    {
        $categories = $this->request('core_course_get_categories');

        if ($categories === null) {
            return false;
        }

        $matchedCategory = collect($categories)->first(function ($category) use ($parentId, $idNumber) {
            if ((int) ($category['parent'] ?? 0) !== (int) $parentId) {
                return false;
            }

            if (isset($category['idnumber']) && (string) $category['idnumber'] !== '') {
                return (string) $category['idnumber'] === (string) $idNumber;
            }

            return is_numeric($idNumber) && (int) $category['id'] === (int) $idNumber;
        });

        if ($matchedCategory) {
            return [
                'id'   => (int) $matchedCategory['id'],
                'path' => $matchedCategory['path'] ?? $this->fetchCategoryPath((int) $matchedCategory['id'], $parentId),
            ];
        }

        $createResult = $this->request('core_course_create_categories', [
            'categories' => [
                0 => [
                    'name'     => $name,
                    'parent'   => $parentId,
                    'idnumber' => (string) $idNumber,
                ],
            ],
        ]);

        if (is_array($createResult) && isset($createResult[0]['id'])) {
            $newId = (int) $createResult[0]['id'];
            $path  = $createResult[0]['path'] ?? $this->fetchCategoryPath($newId, $parentId);

            return [
                'id'   => $newId,
                'path' => $path,
            ];
        }

        return false;
    }

    protected function fetchCategoryPath(int $categoryId, int $parentId): string
    {
        $data = $this->request('core_course_get_categories', [
            'criteria' => [
                ['key' => 'id', 'value' => (string) $categoryId],
            ],
        ]);

        if (is_array($data) && isset($data[0]['path'])) {
            return $data[0]['path'];
        }

        return $parentId > 0 ? "/{$parentId}/{$categoryId}" : "/{$categoryId}";
    }

    public function createCourse(array $courseData): int|false
    {
        $result = $this->request('core_course_create_courses', [
            'courses' => [$courseData],
        ]);

        return (is_array($result) && isset($result[0]['id'])) ? (int) $result[0]['id'] : false;
    }

    public function createCourses(array $coursesData): array
    {
        if (empty($coursesData)) {
            return [];
        }

        return $this->request('core_course_create_courses', [
            'courses' => array_values($coursesData),
        ]) ?? [];
    }

    public function deleteCourses(array|int $courseIds): bool
    {
        $ids = is_array($courseIds) ? $courseIds : [$courseIds];

        return $this->request('core_course_delete_courses', [
            'courseids' => array_values($ids),
        ]) !== null;
    }

    public function updateCourse(int $moodleCourseId, array $updateData): bool
    {
        return $this->request('core_course_update_courses', [
            'courses' => [array_merge(['id' => $moodleCourseId], $updateData)],
        ]) !== null;
    }

    public function getUserByField(string $field, string $value): ?array
    {
        $result = $this->request('core_user_get_users_by_field', [
            'field'  => $field,
            'values' => [$value],
        ]);

        return is_array($result) && isset($result[0]['id']) ? $result[0] : null;
    }

    public function createUser(array $userData): int|false
    {
        if (!empty($userData['email']) && ($existing = $this->getUserByField('email', (string) $userData['email']))) {
            return (int) $existing['id'];
        }

        if (!empty($userData['username']) && ($existing = $this->getUserByField('username', (string) $userData['username']))) {
            return (int) $existing['id'];
        }

        $result = $this->request('core_user_create_users', [
            'users' => [$userData],
        ]);

        return (is_array($result) && isset($result[0]['id'])) ? (int) $result[0]['id'] : false;
    }

    public function createUsers(array $usersData): array
    {
        if (empty($usersData)) {
            return [];
        }

        return $this->request('core_user_create_users', [
            'users' => array_values($usersData),
        ]) ?? [];
    }

    public function updateUser(int $moodleUserId, array $updateData): bool
    {
        return $this->request('core_user_update_users', [
            'users' => [array_merge(['id' => $moodleUserId], $updateData)],
        ]) !== null;
    }

    public function setUserSuspended(int $moodleUserId, bool $suspended = true): bool
    {
        return $this->updateUser($moodleUserId, ['suspended' => $suspended ? 1 : 0]);
    }

    public function enrollUser(int $moodleUserId, int $moodleCourseId, int $roleId = 5): bool
    {
        return $this->enrollUsers([[
            'roleid'   => $roleId,
            'userid'   => $moodleUserId,
            'courseid' => $moodleCourseId,
        ]]);
    }

    public function enrollUsers(array $enrolments): bool
    {
        if (empty($enrolments)) {
            return true;
        }

        return $this->request('enrol_manual_enrol_users', [
            'enrolments' => array_values($enrolments),
        ]) !== null;
    }

    public function unenrollUser(int $moodleUserId, int $moodleCourseId, ?int $roleId = null): bool
    {
        $enrolment = [
            'userid'   => $moodleUserId,
            'courseid' => $moodleCourseId,
        ];

        if ($roleId !== null) {
            $enrolment['roleid'] = $roleId;
        }

        return $this->request('enrol_manual_unenrol_users', [
            'enrolments' => [$enrolment],
        ]) !== null;
    }

    public function getOrCreateCohort(string $name, string $idNumber, string $description = '', int $categoryId = 0): int|false
    {
        $cohorts = $this->request('core_cohort_search_cohorts', [
            'query'   => $idNumber,
            'context' => $categoryId > 0
                ? ['contextlevel' => 'coursecat', 'instanceid' => $categoryId]
                : ['contextlevel' => 'system', 'instanceid' => 0],
        ]);

        if (is_array($cohorts) && isset($cohorts['cohorts'])) {
            $matched = collect($cohorts['cohorts'])->first(
                fn($c) => (string) ($c['idnumber'] ?? '') === $idNumber || strcasecmp((string) ($c['name'] ?? ''), $name) === 0
            );
            if ($matched && isset($matched['id'])) {
                return (int) $matched['id'];
            }
        }

        $created = $this->request('core_cohort_create_cohorts', [
            'cohorts' => [[
                'categorytype' => $categoryId > 0
                    ? ['type' => 'id', 'value' => (string) $categoryId]
                    : ['type' => 'system', 'value' => ''],
                'name'              => $name,
                'idnumber'          => $idNumber,
                'description'       => $description,
                'descriptionformat' => 1,
            ]],
        ]);

        return (is_array($created) && isset($created[0]['id'])) ? (int) $created[0]['id'] : false;
    }

    public function addCohortMembers(array $members): bool
    {
        if (empty($members)) {
            return true;
        }

        return $this->request('core_cohort_add_cohort_members', [
            'members' => array_values($members),
        ]) !== null;
    }

    public function assignStudentToCohort(int $moodleUserId, int $moodleCohortId): bool
    {
        return $this->addCohortMembers([[
            'cohorttype' => ['type' => 'id', 'value' => (string) $moodleCohortId],
            'usertype'   => ['type' => 'id', 'value' => (string) $moodleUserId],
        ]]);
    }

    public function getCourseGrades(int $moodleCourseId, ?int $moodleUserId = null): ?array
    {
        $params = ['courseid' => $moodleCourseId];
        if ($moodleUserId !== null) {
            $params['userid'] = $moodleUserId;
        }

        return $this->request('gradereport_user_get_grade_items', $params);
    }

    public function generateMoodleSsoUrl($user): string
    {
        $driver   = (string) config('moodle.sso_driver', 'oauth2');
        $issuerId = (string) config('moodle.oauth.issuer_id', '');

        if ($driver === 'oauth2' && $issuerId !== '') {
            return $this->rootUrl
                . '/auth/oauth2/login.php?id=' . urlencode($issuerId)
                . '&wantsurl=' . urlencode($this->rootUrl);
        }

        $key = Str::random(60);

        $user->update([
            'moodle_user_key'       => $key,
            'moodle_key_expires_at' => now()->addMinutes(1),
        ]);

        $username = $user->username ?? $user->matric_number ?? $user->staffId ?? $user->email;
        $ssoPath  = '/' . ltrim((string) config('moodle.sso_path', '/auth/userkey/login.php'), '/');

        return $this->rootUrl . "{$ssoPath}?key={$key}&username=" . urlencode((string) $username);
    }

    /**
     * Provision full Faculty -> Department -> Programme -> Session/Cohort -> Level category tree and Course.
     */
    public function provisionCourseTree(
        object $programme,
        int|string $levelId,
        string $levelName,
        string $academicSession,
        object $course,
        int|string $semester,
        int|string $bridgeRecordId,
        ?object $cohort = null
    ) {
        $department  = $programme->department ?? null;
        $faculty     = $department?->faculty ?? null;
        $periodLabel = $cohort ? $cohort->name : "Session {$academicSession}";
        $sessionSlug = $cohort ? ('cohort_' . $cohort->id) : (string) $academicSession;

        $mapping = MoodleDepartmentLevelMapping::where([
            'department_id' => $department ? $department->id : 0,
            'programme_id'  => $programme->id,
            'level_id'      => $levelId,
            'session_slug'  => $sessionSlug,
        ])->first();

        if ($mapping) {
            $pathSegments = array_values(array_filter(explode('/', $mapping->moodle_path)));

            $facMoodleId  = $pathSegments[0] ?? ($faculty?->id ?? 2);
            $deptMoodleId = $pathSegments[1] ?? ($department?->id ?? 9);
            $progMoodleId = $pathSegments[2] ?? $programme->id;
            $sessMoodleId = $pathSegments[3] ?? $mapping->moodle_category_id;

            $facCategory  = $this->getOrCreateCategory($faculty->name ?? 'Faculty', 0, $facMoodleId);
            $deptCategory = $this->getOrCreateCategory($department->name ?? 'Department', $facCategory['id'], $deptMoodleId);
            $progCategory = $this->getOrCreateCategory($programme->name, $deptCategory['id'], $progMoodleId);
            $sessCategory = $this->getOrCreateCategory($periodLabel, $progCategory['id'], $sessMoodleId);
            $lvlCategory  = $this->getOrCreateCategory($levelName, $sessCategory['id'], $mapping->moodle_category_id);

            if (!$lvlCategory) {
                return false;
            }

            $targetCategoryId = $lvlCategory['id'];
        } else {
            $facCategory = $this->getOrCreateCategory($faculty->name ?? 'Faculty', 0, 'fac_' . ($faculty->id ?? 2));
            if (!$facCategory || !isset($facCategory['id'])) {
                return false;
            }

            $deptCategory = $this->getOrCreateCategory($department->name ?? 'Department', $facCategory['id'], 'dept_' . ($department->id ?? 9));
            if (!$deptCategory || !isset($deptCategory['id'])) {
                return false;
            }

            $progCategory = $this->getOrCreateCategory($programme->name, $deptCategory['id'], 'prog_' . $programme->id);
            $sessCategory = $this->getOrCreateCategory($periodLabel, $progCategory['id'], 'period_' . $programme->id . '_' . Str::slug($sessionSlug));
            $lvlCategory  = $this->getOrCreateCategory($levelName, $sessCategory['id'], 'lvl_' . $programme->id . '_' . Str::slug($sessionSlug) . '_' . $levelId);

            if (!$lvlCategory || !isset($lvlCategory['id'])) {
                return false;
            }

            $targetCategoryId = $lvlCategory['id'];

            MoodleDepartmentLevelMapping::create([
                'department_id'      => $department ? $department->id : 0,
                'programme_id'       => $programme->id,
                'level_id'           => $levelId,
                'session_slug'       => $sessionSlug,
                'moodle_category_id' => $targetCategoryId,
                'moodle_path'        => $lvlCategory['path'],
            ]);
        }

        $cleanPeriod = str_replace(['/', ' '], '', (string) ($cohort?->code ?: $cohort?->name ?: $academicSession));
        $shortName   = strtoupper($course->code . '-' . $cleanPeriod . '-S' . $semester);

        return $this->createCourse([
            'fullname'   => $course->code . ': ' . $course->name . ' (' . ($cohort?->name ?? $academicSession) . ')',
            'shortname'  => $shortName,
            'categoryid' => $targetCategoryId,
            'idnumber'   => 'portal_pcp_' . $bridgeRecordId,
        ]);
    }
}
