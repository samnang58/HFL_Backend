<?php

namespace App\Database\Connectors;

use Illuminate\Database\Connectors\MySqlConnector;

final class SecureMySqlConnector extends MySqlConnector
{
    use EnforcesMySqlTls;
}
