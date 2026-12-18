<?php

use App\Database\Connectors\SecureMySqlConnector;
use App\Services\MySqlTlsPolicy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Pdo\Mysql as MysqlDriver;

function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

ensure(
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
    'Isolated negative TLS smoke guard failed.'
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
    && $base['host'] === 'hfl-tls-db'
    && (int) $base['port'] === 3306
    && $base['database'] === 'hfl_tls_test'
    && $base['username'] === 'hfl_tls_user'
    && empty($base['url'])
    && empty($base['unix_socket'])
    && $app->make('db.factory')->createConnector([
        'driver' => 'mysql',
    ]) instanceof SecureMySqlConnector,
    'Unexpected effective database configuration.'
);

$goodCa = '/tmp/hfl-ca.pem';
$wrongCa = '/tmp/hfl-wrong-ca.pem';

MySqlTlsPolicy::validateCa($goodCa);
MySqlTlsPolicy::validateCa($wrongCa);

ensure(
    hash_file('sha256', $goodCa) !==
        hash_file('sha256', $wrongCa),
    'CA fixtures must be different.'
);

$goodIp = gethostbyname('hfl-tls-db');
$wrongIp = gethostbyname('hfl-tls-wrong-name');

ensure(
    filter_var($goodIp, FILTER_VALIDATE_IP) !== false
    && $goodIp === $wrongIp,
    'Hostname aliases must resolve to the same server.'
);

echo "Both CA fixtures valid and distinct: PASS\n";
echo "Hostname alias reaches same server: PASS\n";

function attempt(
    array $overrides,
    string $ca,
    ?string $expectedError,
    string $label
): void {
    global $base;

    DB::purge('hfl_tls_negative');

    config([
        'mysql_tls.ca' => $ca,
        'database.connections.hfl_tls_negative' =>
            array_replace($base, $overrides),
    ]);

    try {
        $pdo = DB::connection('hfl_tls_negative')->getPdo();
    } catch (Throwable $e) {
        ensure(
            $expectedError !== null
            && get_class($e) === RuntimeException::class
            && $e->getMessage() === $expectedError
            && $e->getPrevious() === null,
            $label . ': unexpected rejection.'
        );

        echo $label . ": PASS\n";
        return;
    } finally {
        DB::purge('hfl_tls_negative');
    }

    ensure(
        $expectedError === null,
        $label . ': insecure connection accepted.'
    );

    ensure(
        $pdo->query('SELECT DATABASE()')->fetchColumn()
            === 'hfl_tls_test',
        'Unexpected database identity.'
    );

    $tls = $pdo->query(
        "SHOW SESSION STATUS WHERE Variable_name IN "
        . "('Ssl_cipher', 'Ssl_version')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    ensure(
        !empty($tls['Ssl_cipher'])
        && in_array(
            $tls['Ssl_version'] ?? null,
            ['TLSv1.2', 'TLSv1.3'],
            true
        ),
        'Positive control did not negotiate TLS.'
    );

    echo $label . ": PASS\n";
}

$connectionError = 'Required MySQL TLS connection failed.';

try {
    attempt([], $goodCa, null,
        'Initial trusted TLS control');

    attempt([], $wrongCa, $connectionError,
        'Wrong CA rejected');

    attempt(
        ['host' => 'hfl-tls-wrong-name'],
        $goodCa,
        $connectionError,
        'Wrong hostname rejected'
    );

    attempt(
        [],
        '',
        'MySQL TLS requires a valid readable CA certificate bundle.',
        'Missing CA rejected'
    );

    attempt(
        [
            'host' => 'hfl-tls-wrong-name',
            'options' => [
                MysqlDriver::ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
        ],
        $goodCa,
        $connectionError,
        'Verification disable override blocked'
    );

    attempt(
        [
            'options' => [
                MysqlDriver::ATTR_SSL_CAPATH => '/tmp',
            ],
        ],
        $goodCa,
        'Unsupported PDO option for required MySQL TLS.',
        'Unsupported TLS option rejected'
    );

    attempt(
        [
            'options' => [
                MysqlDriver::ATTR_SSL_CA => $wrongCa,
                MysqlDriver::ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
        ],
        $goodCa,
        null,
        'Application CA policy overrides connection options'
    );

    attempt([], $goodCa, null,
        'Final trusted TLS control');

    echo "Certificate security scenarios: 8/8 PASS\n";
    echo "===== NEGATIVE TLS VERIFICATION PASSED =====\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Negative TLS verification failed.\n");

    if (
        get_class($e) === RuntimeException::class
        && preg_match(
            '/^[A-Za-z .:-]+$/D',
            $e->getMessage()
        )
    ) {
        fwrite(STDERR, $e->getMessage() . "\n");
    }

    exit(1);
}
