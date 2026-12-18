<?php

use App\Database\Connectors\SecureMySqlConnector;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

ensure(
    getenv('HFL_ISOLATED_MYSQL_TLS_SMOKE') === '1'
    && getenv('APP_ENV') === 'production'
    && getenv('DB_HOST') === 'hfl-tls-wrong-name'
    && getenv('DB_DATABASE') === 'hfl_tls_test'
    && getenv('DB_USERNAME') === 'hfl_tls_user'
    && getenv('DB_PASSWORD') !== false
    && getenv('DB_PASSWORD') !== ''
    && getenv('DB_URL') === ''
    && getenv('DATABASE_URL') === ''
    && getenv('MYSQL_ATTR_SSL_CA') === '/tmp/hfl-missing-ca.pem'
    && getenv('HFL_MYSQL_TLS_REQUIRED') === 'true'
    && getcwd() === '/app'
    && !file_exists('.env')
    && !file_exists('.env.production')
    && is_file('bootstrap/cache/config.php'),
    'Isolated cached smoke guard failed.'
);

require 'vendor/autoload.php';

$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

ensure(
    $app->configurationIsCached()
    && $app->environment() === 'production'
    && config('database.default') === 'mysql'
    && config('database.connections.mysql.driver') === 'mysql'
    && config('database.connections.mysql.host') === 'hfl-tls-db'
    && (int) config('database.connections.mysql.port') === 3306
    && config('database.connections.mysql.database') === 'hfl_tls_test'
    && config('database.connections.mysql.username') === 'hfl_tls_user'
    && empty(config('database.connections.mysql.url'))
    && empty(config('database.connections.mysql.unix_socket'))
    && config('mysql_tls.ca') === '/tmp/hfl-ca.pem'
    && config('mysql_tls.required') === false,
    'Unexpected cached database configuration.'
);

ensure(
    $app->make('db.factory')->createConnector([
        'driver' => 'mysql',
    ]) instanceof SecureMySqlConnector,
    'Cached secure connector registration failed.'
);

echo "Cached production configuration: PASS\n";
echo "Runtime environment overrides ignored: PASS\n";
echo "Cached secure connector registration: PASS\n";

function verifySession(string $label): int
{
    $pdo = DB::connection('mysql')->getPdo();

    $identity = $pdo->query(
        'SELECT CONNECTION_ID() AS id, DATABASE() AS db, '
        . '@@require_secure_transport AS secure_transport'
    )->fetch(PDO::FETCH_ASSOC);

    $tls = $pdo->query(
        "SHOW SESSION STATUS WHERE Variable_name IN "
        . "('Ssl_cipher', 'Ssl_version')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    ensure(
        $identity['db'] === 'hfl_tls_test'
        && (int) $identity['secure_transport'] === 1
        && (int) $identity['id'] > 0
        && !empty($tls['Ssl_cipher'])
        && in_array(
            $tls['Ssl_version'] ?? null,
            ['TLSv1.2', 'TLSv1.3'],
            true
        )
        && !$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),
        'Invalid verified TLS session.'
    );

    echo $label . ": PASS\n";
    echo "  Connection ID: " . $identity['id'] . "\n";
    echo "  TLS version: " . $tls['Ssl_version'] . "\n";

    return (int) $identity['id'];
}

try {
    $first = verifySession('Cached initial connection');

    DB::disconnect('mysql');
    DB::reconnect('mysql');

    $second = verifySession('Disconnected and reconnected session');

    DB::purge('mysql');

    $third = verifySession('Purged and recreated session');

    config(['mysql_tls.ca' => '/tmp/hfl-missing-ca.pem']);

    DB::disconnect('mysql');

    $rejected = false;

    try {
        DB::reconnect('mysql')->getPdo();
    } catch (Throwable $e) {
        ensure(
            get_class($e) === RuntimeException::class
            && $e->getMessage() ===
                'MySQL TLS requires a valid readable CA certificate bundle.'
            && $e->getPrevious() === null,
            'Unexpected reconnect exception.'
        );

        $rejected = true;
    }

    ensure($rejected, 'Missing CA accepted during reconnect.');

    echo "Reconnect with missing CA rejected: PASS\n";

    DB::purge('mysql');

    config(['mysql_tls.ca' => '/tmp/hfl-ca.pem']);

    $fourth = verifySession('Restored CA connection');

    ensure(
        count(array_unique([
            $first, $second, $third, $fourth
        ])) === 4,
        'Expected four distinct MySQL sessions.'
    );

    DB::purge('mysql');

    echo "Distinct verified TLS connection IDs: 4/4 PASS\n";
    echo "===== CACHED MYSQL TLS RECONNECT PASSED =====\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Cached TLS reconnect failed: "
        . get_class($e) . "\n");
    exit(1);
}
