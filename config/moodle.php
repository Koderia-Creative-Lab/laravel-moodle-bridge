<?php

return [
    'url' => env('LMS_URL', env('MOODLE_URL', '')),
    'token' => env('LMS_TOKEN', env('MOODLE_TOKEN', '')),
    'timeout' => (int) env('MOODLE_TIMEOUT', 30),
    'verify_ssl' => (bool) env('MOODLE_VERIFY_SSL', false),
    'sso_path' => env('MOODLE_SSO_PATH', '/auth/userkey/login.php'),
    'service_name' => env('MOODLE_SERVICE_NAME', 'Laravel Portal Bridge'),
    'default_role_id' => (int) env('MOODLE_DEFAULT_ROLE_ID', 5),
    'auto_sync_enrollment' => (bool) env('MOODLE_AUTO_SYNC_ENROLLMENT', true),

    /*
    |--------------------------------------------------------------------------
    | Required Moodle Web Service Functions
    |--------------------------------------------------------------------------
    | Registered automatically on the Moodle external service by `moodle:setup`.
    */
    'ws_functions' => [
        'core_webservice_get_site_info',
        'core_course_get_categories',
        'core_course_create_categories',
        'core_course_create_courses',
        'core_course_update_courses',
        'core_course_delete_courses',
        'core_user_get_users_by_field',
        'core_user_create_users',
        'core_user_update_users',
        'enrol_manual_enrol_users',
        'enrol_manual_unenrol_users',
        'core_cohort_search_cohorts',
        'core_cohort_create_cohorts',
        'core_cohort_add_cohort_members',
        'gradereport_user_get_grade_items',
    ],
];
