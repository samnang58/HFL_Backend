<?php

// Draft v1 receiver. No production or staging activation in this phase.
return [
    'integrity_audit' => env('HFL_YC_INTEGRITY_AUDIT', false),
    'monitor' => env('HFL_YC_MONITOR_ENABLED', false),
    'query_review' => env('HFL_YC_QUERY_REVIEW', false),
    'photo_worker' => env('HFL_YC_PHOTO_WORKER', false),
    'photo_review' => env('HFL_YC_PHOTO_REVIEW', false),
    'photo_hosts' => env('HFL_YC_PHOTO_HOSTS', ''),
    'logistics_review' => env('HFL_YC_LOGISTICS_REVIEW', false),
    'customer_review' => env('HFL_YC_CUSTOMER_REVIEW', false),
    'receive' => env('HFL_YC_RECEIVE_ENABLED', false),
    'inbound_token' => env('HFL_YC_INBOUND_TOKEN', ''),
];
