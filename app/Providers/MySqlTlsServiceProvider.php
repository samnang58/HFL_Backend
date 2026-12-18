<?php

namespace App\Providers;

use App\Database\Connectors\SecureMySqlConnector;
use App\Database\Connectors\SecureMariaDbConnector;
use Illuminate\Support\ServiceProvider;

final class MySqlTlsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            'db.connector.mysql',
            SecureMySqlConnector::class
        );

        $this->app->bind(
            'db.connector.mariadb',
            SecureMariaDbConnector::class
        );
    }
}
