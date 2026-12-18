<?php

namespace App\Database\Connectors;

use App\Services\MySqlTlsPolicy;
use PDO;
use Pdo\Mysql;
use RuntimeException;
use Throwable;

trait EnforcesMySqlTls
{
    public function createConnection(
        $dsn,
        #[\SensitiveParameter] array $config,
        array $options
    ) {
        if (!MySqlTlsPolicy::required(
            app()->environment(),
            config('mysql_tls.required', false)
        )) {
            return parent::createConnection(
                $dsn, $config, $options
            );
        }

        $host = $config['host'] ?? null;
        $port = $config['port'] ?? 3306;
        $database = $config['database'] ?? null;

        if (
            !is_string($host) ||
            strlen($host) > 253 ||
            !preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]*\z/', $host) ||
            strtolower(rtrim($host, '.')) === 'localhost' ||
            !in_array($config['unix_socket'] ?? '', ['', null], true) ||
            !(is_int($port) || is_string($port)) ||
            filter_var($port, FILTER_VALIDATE_INT, [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 65535,
                ],
            ]) === false ||
            !is_string($database) ||
            !preg_match('/\A[A-Za-z0-9_$.-]+\z/', $database) ||
            $dsn !== $this->getDsn($config)
        ) {
            throw new RuntimeException(
                'Required MySQL TLS needs a valid TCP connection.'
            );
        }

        $secureOptions = MySqlTlsPolicy::options(
            config('mysql_tls.ca')
        );

        $allowed = [
            PDO::ATTR_CASE,
            PDO::ATTR_ERRMODE,
            PDO::ATTR_ORACLE_NULLS,
            PDO::ATTR_STRINGIFY_FETCHES,
            PDO::ATTR_EMULATE_PREPARES,
            PDO::ATTR_PERSISTENT,
            PDO::ATTR_DEFAULT_FETCH_MODE,
            PDO::ATTR_TIMEOUT,
            Mysql::ATTR_SSL_CA,
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT,
        ];

        foreach (array_keys($options) as $attribute) {
            if (!in_array($attribute, $allowed, true)) {
                throw new RuntimeException(
                    'Unsupported PDO option for required MySQL TLS.'
                );
            }
        }

        $options = array_replace(
            $options,
            $secureOptions,
            [
                PDO::ATTR_CASE => PDO::CASE_NATURAL,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        try {
            $connection = parent::createConnection(
                $dsn, $config, $options
            );

            $status = $connection->query(
                "SHOW SESSION STATUS WHERE Variable_name IN "
                . "('Ssl_cipher', 'Ssl_version')"
            )->fetchAll(PDO::FETCH_KEY_PAIR);

            if (
                !is_string($status['Ssl_cipher'] ?? null) ||
                trim($status['Ssl_cipher']) === '' ||
                !in_array(
                    $status['Ssl_version'] ?? null,
                    ['TLSv1.2', 'TLSv1.3'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Unprotected MySQL session.'
                );
            }

            return $connection;
        } catch (Throwable $e) {
            unset($connection);

            // Never attach the original connection exception.
            throw new RuntimeException(
                'Required MySQL TLS connection failed.'
            );
        }
    }
}
