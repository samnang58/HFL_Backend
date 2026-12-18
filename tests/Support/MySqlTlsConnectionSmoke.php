<?php

use App\Database\Connectors\SecureMySqlConnector;
use App\Services\MySqlTlsPolicy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

function requireCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

requireCheck(
    getenv('HFL_ISOLATED_MYSQL_TLS_SMOKE') === '1'
    && getenv('APP_ENV') === 'production'
    && getenv('DB_CONNECTION') === 'mysql'
    && getenv('DB_HOST') === 'hfl-tls-db'
    && getenv('DB_PORT') === '3306'
    && getenv('DB_DATABASE') === 'hfl_tls_test'
    && getenv('DB_USERNAME') === 'hfl_tls_user'
    && getenv('DB_PASSWORD') !== false
    && getenv('DB_PASSWORD') !== ''
    && getenv('DB_URL') === ''
    && getenv('DATABASE_URL') === ''
    && getenv('MYSQL_ATTR_SSL_CA') === '/tmp/hfl-ca.pem'
    && getcwd() === '/app'
    && !file_exists('.env')
    && !file_exists('.env.production')
    && !file_exists('bootstrap/cache/config.php'),
    'Isolated TLS smoke guard failed.'
);

require 'vendor/autoload.php';

$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

requireCheck(
    $app->environment() === 'production'
    && config('mysql_tls.required') === false
    && MySqlTlsPolicy::required(
        $app->environment(),
        config('mysql_tls.required')
    ),
    'Production TLS requirement was not enforced.'
);

requireCheck(
    config('database.default') === 'mysql'
    && config('database.connections.mysql.host') === 'hfl-tls-db'
    && config('database.connections.mysql.database') === 'hfl_tls_test'
    && config('database.connections.mysql.username') === 'hfl_tls_user'
    && empty(config('database.connections.mysql.url'))
    && empty(config('database.connections.mysql.unix_socket'))
    && config('mysql_tls.ca') === '/tmp/hfl-ca.pem',
    'Unexpected effective database configuration.'
);

requireCheck(
    $app->make('db.factory')->createConnector([
        'driver' => 'mysql',
    ]) instanceof SecureMySqlConnector,
    'Secure MySQL connector was not resolved.'
);

echo "Production TLS policy: ACTIVE\n";
echo "Secure connector resolution: PASS\n";

function verifySession(PDO $pdo, string $label): void
{
    $identity = $pdo->query(
        'SELECT DATABASE() AS db_name, '
        . 'VERSION() AS server_version, '
        . '@@require_secure_transport AS secure_transport'
    )->fetch(PDO::FETCH_ASSOC);

    requireCheck(
        $identity['db_name'] === 'hfl_tls_test'
        && str_starts_with($identity['server_version'], '8.4.')
        && (int) $identity['secure_transport'] === 1,
        'Unexpected synthetic database identity.'
    );

    $tls = $pdo->query(
        "SHOW SESSION STATUS WHERE Variable_name IN "
        . "('Ssl_cipher', 'Ssl_version')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    requireCheck(
        is_string($tls['Ssl_cipher'] ?? null)
        && trim($tls['Ssl_cipher']) !== ''
        && in_array(
            $tls['Ssl_version'] ?? null,
            ['TLSv1.2', 'TLSv1.3'],
            true
        ),
        'Encrypted TLS session not verified.'
    );

    requireCheck(
        !$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),
        'Native prepared statements not enabled.'
    );

    $statement = $pdo->prepare('SELECT ? AS test_value');
    $statement->execute([42]);

    requireCheck(
        (int) $statement->fetchColumn() === 42,
        'Prepared statement failed.'
    );

    echo $label . ": PASS\n";
    echo "  MySQL version: " . $identity['server_version'] . "\n";
    echo "  TLS version: " . $tls['Ssl_version'] . "\n";
    echo "  TLS cipher: " . $tls['Ssl_cipher'] . "\n";
}

try {
    verifySession(
        DB::connection()->getPdo(),
        'Default Laravel PDO connection'
    );

    $split = config('database.connections.mysql');

    $split['read'] = ['host' => 'hfl-tls-db'];
    $split['write'] = ['host' => 'hfl-tls-db'];

    config(['database.connections.hfl_tls_split' => $split]);

    $connection = DB::connection('hfl_tls_split');

    $read = $connection->getReadPdo();
    $write = $connection->getPdo();

    requireCheck(
        $read !== $write,
        'Read and write PDO sessions were not distinct.'
    );

    verifySession($read, 'Named Laravel read PDO connection');
    verifySession($write, 'Named Laravel write PDO connection');

    DB::purge('hfl_tls_split');
    DB::purge('mysql');

    echo "Distinct verified PDO sessions: 3\n";
    echo "Native prepared statements: PASS\n";
    echo "===== LARAVEL PDO TLS SMOKE PASSED =====\n";
} catch (Throwable $e) {
    fwrite(STDERR, "TLS smoke failed: " . get_class($e) . "\n");
    exit(1);
}
