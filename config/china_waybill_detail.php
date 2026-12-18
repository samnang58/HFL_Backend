<?php

return [
    // Local/testing pilot only. Do not reuse the legacy bulk sync token.
    'enabled' => env('CHINA_WAYBILL_DETAIL_ENABLED', false),
    'token' => env('CHINA_WAYBILL_DETAIL_TOKEN', ''),
    'allowed_waybills' => env('CHINA_WAYBILL_DETAIL_ALLOWED_WAYBILLS', ''),
];
