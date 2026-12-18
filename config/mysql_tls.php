<?php

return [
    // Production always requires protected MySQL connections.
    // This flag can additionally require TLS elsewhere.
    'required' => env('HFL_MYSQL_TLS_REQUIRED', false),

    // Install the provider-approved public CA certificate
    // outside the repository and public web root.
    'ca' => env('MYSQL_ATTR_SSL_CA', ''),
];
