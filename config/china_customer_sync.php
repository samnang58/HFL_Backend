<?php

return [

    // Keep disabled until YangCheng integration is approved.
    'enabled' => env('CHINA_CUSTOMER_SYNC_ENABLED', false),

    // YangCheng API details are pending confirmation.
    'base_url' => env('CHINA_CUSTOMER_SYNC_BASE_URL', ''),
    'endpoint' => env('CHINA_CUSTOMER_SYNC_ENDPOINT', ''),
    'token' => env('CHINA_CUSTOMER_SYNC_TOKEN', ''),

    'queue' => 'china-customers',

    'connect_timeout' => 5,
    'timeout' => 15,

    'tries' => 3,
    'backoff' => [30, 60, 120],

];
