<?php

return [
    // Mock endpoints require explicit opt-in and are never
    // available outside local or testing environments.
    'enabled' => env('CHINA_MOCK_ENABLED', false),

    // No default credential is permitted.
    'token' => env('CHINA_MOCK_TOKEN', ''),
];
