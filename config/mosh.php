<?php
return [
    'spec' => json_decode(file_get_contents(resource_path('api-spec.json')), true),
    'allow_setup' => env('MOSH_ALLOW_SETUP', true),
    'demo_data' => env('MOSH_DEMO_DATA', false),
    'max_file_bytes' => null, // R34: attachment size is constrained by actual storage/runtime only.
    // Only the primary admin sees the general board. No delegated account/employee pairs.
    'general_task_accounts' => [],
    // Work handbook editors must match both the account and its linked employee.
    'handbook_editor_accounts' => [
        'USR-01M86Y28NJ9H4CE509RA38J3HW' => 'EMP-01M86Y28NF220FMA5BJ52MT488',
        'USR-01M8B9E701QZZZ15M6DMJTS21K' => 'EMP/00493',
    ],
    // Account and employee pairs authorized for the private external directory.
    'external_contact_accounts' => [
        'USR-01M86Y28NJ9H4CE509RA38J3HW' => 'EMP-01M86Y28NF220FMA5BJ52MT488',
        'USR-01M895XGKS04D5B4N5Q4GDH582' => 'EMP/00491',
        'USR-01M8B9E701QZZZ15M6DMJTS21K' => 'EMP/00493',
    ],
    'publishing_calendar_accounts' => [
        'USR-01M8BET18YJ56TFJRF3YRNXWEP' => 'EMP/00502',
    ],
    'personal_publishing_accounts' => [
        'USR-01M8B9WHB60379K0C989Y39DHP' => 'EMP/00500',
        'USR-01M8BET18YJ56TFJRF3YRNXWEP' => 'EMP/00502',
    ],
    'company_followup_accounts' => [
        'USR-01M8RZ4W0PZG3NXCCRY5E2GV98' => 'EMP/00541',
    ],
    'key_account_task_accounts' => [
        'USR-01M8B9XPBAZBK6Q4KPP2RGHP0E' => 'EMP/00498',
        'USR-01M8B9V2264MGBHGNW2KMYE61D' => 'EMP/00499',
        'USR-01M8BEQF6ZYKZZDEJR7PZZX6JK' => 'EMP/00501',
        'USR-01M8B9RSQYAF7Y13V9THM9PDD3' => 'EMP/00497',
    ],
    'key_account_task_destinations' => [
        'design' => ['department' => 'التصميم', 'employeeId' => 'EMP/00492', 'label' => 'وليد حداد — التصميم'],
        'photo' => ['department' => 'التصوير', 'label' => 'قسم التصوير'],
    ],
    'frontend_origins' => array_filter(array_map('trim', explode(',', env('FRONTEND_ORIGINS', 'http://localhost:8080,http://127.0.0.1:8080')))),
];
