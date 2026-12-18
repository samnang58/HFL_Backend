<?php
return [
    // Independent enable switch. Keep ERPNEXT_SYNC_ENABLED=false while testing.
    'enabled' => filter_var(env('HFL_ERPNEXT_PIPELINE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'china_sync_enabled' => filter_var(env('HFL_CHINA_SYNC_ENABLED', false), FILTER_VALIDATE_BOOL),
    'mysqldump_path' => env('HFL_MYSQLDUMP_PATH', '/opt/homebrew/bin/mysqldump'),
    'max_per_type' => (int) env('HFL_ERPNEXT_MAX_PER_TYPE', 150),
];
