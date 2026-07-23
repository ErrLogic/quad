<?php

return [
    'config' => [
        'base_url' => env('QUADRANG_BASE_URL', 'https://quadrang.steradian.co.id'),
        'username' => env('QUADRANG_USERNAME', ''),
        'password' => env('QUADRANG_PASSWORD', ''),
        'latitude' => env('QUADRANG_LATITUDE', ''),
        'longitude' => env('QUADRANG_LONGITUDE', ''),
        'timezone' => env('QUADRANG_TIMEZONE', 'Asia/Jakarta'),
        'default_task' => env('QUADRANG_DEFAULT_TASK', 'Developing Cross Border Service Phase 2 dan Treasury MTM Report Phase 1'),
    ],
];
