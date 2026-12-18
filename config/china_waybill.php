<?php

return [
    // Keep API and CLI queue admission disabled until deployment is ready.
    'background_submission_enabled' => env(
        'CHINA_WAYBILL_BACKGROUND_SUBMISSION_ENABLED',
        false
    ),

    // Real API access requires explicit real mode and credentials.
    // The separate package synchronization flag remains independent.
    'mode' => env('CHINA_API_MODE', 'disabled'),
    'base_url' => env('CHINA_API_URL', ''),
    'endpoint' => env(
        'CHINA_API_ENDPOINT',
        '/api/WayBill/QueryWayBillSpeed'
    ),
    'token' => env('CHINA_API_TOKEN', ''),

    // Preserve existing defaults during configuration migration.
    'timeout' => (int) env('CHINA_API_TIMEOUT', 60),
    'max_attempts' => (int) env('CHINA_API_MAX_ATTEMPTS', 1),
    'page_size' => (int) env('CHINA_API_PAGE_SIZE', 100),
    'max_pages' => (int) env('CHINA_API_MAX_PAGES', 500),

    'form_no' => env('CHINA_API_FORM_NO', 'ty-sy'),
    'stock_id' => env('CHINA_API_STOCK_ID', '1'),
    'date_range' => env('CHINA_API_DATE_RANGE', ''),
    'image_base' => env('CHINA_API_IMAGE_BASE', ''),

    // Defaults used when discovering containers from WayBill data.
    'defaults' => [
        'container_type' => env(
            'CHINA_DEFAULT_CONTAINER_TYPE',
            '40HQ'
        ),
        'shipping_mode' => env(
            'CHINA_DEFAULT_SHIPPING_MODE',
            'SEA'
        ),
        'origin' => env('CHINA_DEFAULT_ORIGIN', 'China'),
        'destination' => env(
            'CHINA_DEFAULT_DESTINATION',
            'Cambodia'
        ),
        'location' => env(
            'CHINA_DEFAULT_LOCATION',
            'China Warehouse'
        ),
        'container_status' => env(
            'CHINA_DEFAULT_CONTAINER_STATUS',
            'Loading'
        ),
    ],
];
