<?php

namespace App\Database\Connectors;

use Illuminate\Database\Connectors\MariaDbConnector;

final class SecureMariaDbConnector extends MariaDbConnector
{
    use EnforcesMySqlTls;
}
