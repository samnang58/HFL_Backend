<?php

use App\Database\Connectors\SecureMySqlConnector;
use App\Services\MySqlTlsPolicy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

ensure(
    getenv('HFL_ISOLATED_MYSQL_DOWNGRADE_SMOKE') === '1'
    && getenv('APP_ENV') === 'production'
    && getenv('DB_CONNECTION') === 'mysql'
    && getenv('DB_HOST') === 'hfl-tls-plain-db'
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
    'Isolated downgrade smoke guard failed.'
);

require 'vendor/autoload.php';

$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$base = config('database.connections.mysql');

ensure(
    $app->environment() === 'production'
    && config('database.default') === 'mysql'
    && config('mysql_tls.required') === false
    && $base['driver'] === 'mysql'
    && $base['host'] === 'hfl-tls-plain-db'
    && (int) $base['port'] === 3306
    && $base['database'] === 'hfl_tls_test'
    && $base['username'] === 'hfl_tls_user'
    && empty($base['url'])
    && empty($base['unix_socket'])
    && $app->make('db.factory')->createConnector([
        'driver' => 'mysql',
    ]) instanceof SecureMySqlConnector,
    'Unexpected effective connection configuration.'
);

MySqlTlsPolicy::validateCa('/tmp/hfl-ca.pem');

$mode = $argv[1] ?? '';

try {
    if ($mode === 'control') {
        // Deliberately insecure positive control.
        // Synthetic database and credentials only.
        $pdo = new PDO(
            'mysql:host=hfl-tls-plain-db;port=3306;dbname=hfl_tls_test',
            getenv('DB_USERNAME'),
            getenv('DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_PERSISTENT => false,
            ]
        );

        $identity = $pdo->query(
            "SELECT DATABASE() AS db_name,
             VERSION() AS server_version,
             @@require_secure_transport AS secure_transport,
             (@@global.tls_version = '') AS tls_disabled"
        )->fetch(PDO::FETCH_ASSOC);

        ensure(
            $identity['db_name'] === 'hfl_tls_test'
            && str_starts_with($identity['server_version'], '8.4.')
            && (int) $identity['secure_transport'] === 0
            && (int) $identity['tls_disabled'] === 1,
            'Unexpected plaintext fixture identity.'
        );

        $status = $pdo->query(
            "SHOW SESSION STATUS LIKE 'Ssl_cipher'"
        )->fetch(PDO::FETCH_NUM);

        ensure(
            is_array($status) && $status[1] === '',
            'Plaintext control unexpectedly negotiated TLS.'
        );

        $pdo = null;

        echo "Ordinary plaintext PDO control: PASS\n";
        exit(0);
    }

    ensure($mode === 'protected', 'Unknown test mode.');

    ensure(
        MySqlTlsPolicy::required(
            $app->environment(),
            config('mysql_tls.required')
        ),
        'Production TLS requirement missing.'
    );

    $rejected = false;

    try {
        $pdo = DB::connection()->getPdo();
    } catch (Throwable $e) {
        ensure(
            get_class($e) === RuntimeException::class
            && $e->getMessage()
                === 'Required MySQL TLS connection failed.'
            && $e->getPrevious() === null,
            'Unexpected connection exception.'
        );

        $rejected = true;
    } finally {
        DB::purge('mysql');
    }

    ensure($rejected, 'FAIL: Plaintext PDO accepted.');

    echo "Production plaintext connection rejected: PASS\n";
    echo "Sanitized connection exception: PASS\n";
    echo "Plaintext PDO returned to application: NO\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Downgrade smoke failed.\n");

    if (
        get_class($e) === RuntimeException::class
        && preg_match('/^[A-Za-z .:]+$/D', $e->getMessage())
    ) {
        fwrite(STDERR, $e->getMessage() . "\n");
    }

    exit(1);
}
