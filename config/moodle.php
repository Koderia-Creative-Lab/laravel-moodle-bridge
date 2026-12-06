<?php

return [
    'url' => env('LMS_URL', env('MOODLE_URL', '')),
    'token' => env('LMS_TOKEN', env('MOODLE_TOKEN', '')),
    'timeout' => (int) env('MOODLE_TIMEOUT', 30),
    'verify_ssl' => (bool) env('MOODLE_VERIFY_SSL', false),
    'sso_driver' => env('MOODLE_SSO_DRIVER', 'oauth2'),
    'sso_path' => env('MOODLE_SSO_PATH', '/auth/userkey/login.php'),
    'service_name' => env('MOODLE_SERVICE_NAME', 'Laravel Portal Bridge'),
    'default_role_id' => (int) env('MOODLE_DEFAULT_ROLE_ID', 5),
    'auto_sync_enrollment' => (bool) env('MOODLE_AUTO_SYNC_ENROLLMENT', true),

    /*
    |--------------------------------------------------------------------------
    | OAuth 2 Identity Provider Settings (for Moodle built-in auth_oauth2)
    |--------------------------------------------------------------------------
    */
    'oauth' => [
        'route_prefix' => env('MOODLE_OAUTH_PREFIX', 'oauth/moodle'),
        'guards' => ['student', 'staff', 'web'],
        'issuer_id' => env('MOODLE_OAUTH_ISSUER_ID', ''),
        'issuer_name' => env('MOODLE_OAUTH_ISSUER_NAME', 'Portal SSO'),
        'client_id' => env('MOODLE_OAUTH_CLIENT_ID', ''),
        'client_secret' => env('MOODLE_OAUTH_CLIENT_SECRET', ''),
        'code_ttl' => (int) env('MOODLE_OAUTH_CODE_TTL', 120),
        'token_ttl' => (int) env('MOODLE_OAUTH_TOKEN_TTL', 300),
    ],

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
