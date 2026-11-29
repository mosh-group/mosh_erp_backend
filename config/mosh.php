<?php
return [
    'spec' => json_decode(file_get_contents(resource_path('api-spec.json')), true),
    'allow_setup' => env('MOSH_ALLOW_SETUP', true),
    'demo_data' => env('MOSH_DEMO_DATA', false),
    'max_file_bytes' => null, // R34: attachment size is constrained by actual storage/runtime only.
    // Account and employee pairs authorized for the private external directory.
    'external_contact_accounts' => [
        'USR-01M86Y28NJ9H4CE509RA38J3HW' => 'EMP-01M86Y28NF220FMA5BJ52MT488',
        'USR-01M895XGKS04D5B4N5Q4GDH582' => 'EMP/00491',
        'USR-01M8B9E701QZZZ15M6DMJTS21K' => 'EMP/00493',
    ],
    'frontend_origins' => array_filter(array_map('trim', explode(',', env('FRONTEND_ORIGINS', 'http://localhost:8080,http://127.0.0.1:8080')))),
];
