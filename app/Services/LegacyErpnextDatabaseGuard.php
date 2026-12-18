<?php

namespace App\Services;

final class LegacyErpnextDatabaseGuard
{
    /**
     * Legacy migration tools are local-only.
     *
     * Their external processes do not inherit the secure
     * Laravel PDO connector. Do not use these tools in
     * environments requiring verified MySQL TLS.
     */
    public static function allowed(): bool
    {
        if (
            !app()->environment('local')
            || config('mysql_tls.required', false) !== false
            || config('database.default') !== 'mysql'
        ) {
            return false;
        }

        $connection = config('database.connections.mysql');

        if (!is_array($connection)) {
            return false;
        }

        return ($connection['driver'] ?? null) === 'mysql'
            && in_array(
                $connection['host'] ?? null,
                ['localhost', '127.0.0.1', '::1'],
                true
            )
            && in_array(
                $connection['url'] ?? null,
                [null, ''],
                true
            )
            && !array_key_exists('read', $connection)
            && !array_key_exists('write', $connection);
    }
}
