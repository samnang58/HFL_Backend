<?php
return [
    'base_url' => env('ERPNEXT_BASE_URL', 'https://hfl.dierp.app'),
    'api_key' => env('ERPNEXT_API_KEY', ''),
    'api_secret' => env('ERPNEXT_API_SECRET', ''),
    'enabled' => filter_var(env('ERPNEXT_SYNC_ENABLED', false), FILTER_VALIDATE_BOOL),
    'site_timezone' => env('ERPNEXT_SITE_TIMEZONE', 'Asia/Phnom_Penh'),
    'initial_since' => env('ERPNEXT_SYNC_INITIAL_SINCE', '2000-01-01 00:00:00'),
];
