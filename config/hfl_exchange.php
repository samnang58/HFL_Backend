<?php
return [
    'partner_approved' => env('HFL_CN_PARTNER_APPROVED',false),
    'production' => env('HFL_CN_PRODUCTION',false),
    'auto' => env('HFL_CN_AUTO',false),
    'auto_create' => env('HFL_CN_AUTO_CREATE',false),
    'repair_media' => env('HFL_CN_REPAIR_MEDIA',false),
    'summary_cache' => env('HFL_CN_SUMMARY_CACHE', false),
    'review' => env('HFL_CN_REVIEW', false),
    'schedule' => env('HFL_CN_SCHEDULE', false),
    'receive' => env('HFL_CN_RECEIVE', false),
    'secret' => env('HFL_CN_INBOUND_SECRET', ''),
    'image_host' => env('HFL_CN_IMAGE_HOST', ''),
    'push' => env('HFL_CN_PUSH', false),
];
