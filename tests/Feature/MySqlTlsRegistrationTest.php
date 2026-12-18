<?php

namespace Tests\Feature;

use App\Database\Connectors\SecureMySqlConnector;
use App\Database\Connectors\SecureMariaDbConnector;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class MySqlTlsRegistrationTest extends TestCase
{
    private const CA_ERROR =
        'MySQL TLS requires a valid readable CA certificate bundle.';

    private const TCP_ERROR =
        'Required MySQL TLS needs a valid TCP connection.';

    private function configure(string $name, array $overrides = []): void
    {
        config([
            'mysql_tls.ca' => '',
            'database.connections.' . $name => array_replace([
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'synthetic_tls_test',
                'username' => 'synthetic',
                'password' => 'synthetic-only',
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'options' => [],
            ], $overrides),
        ]);
    }

    private function rejected(Closure $callback, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected TLS policy rejection.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function test_factory_resolves_secure_connectors(): void
    {
        $factory = $this->app->make('db.factory');

        $this->assertInstanceOf(
            SecureMySqlConnector::class,
            $factory->createConnector(['driver' => 'mysql'])
        );

        $this->assertInstanceOf(
            SecureMariaDbConnector::class,
            $factory->createConnector(['driver' => 'mariadb'])
        );
    }

    public function test_production_default_connection_requires_ca(): void
    {
        $this->app->instance('env', 'production');
        config(['mysql_tls.required' => false]);

        $this->configure('hfl_probe');

        $previous = DB::getDefaultConnection();

        DB::setDefaultConnection('hfl_probe');

        try {
            $this->rejected(
                fn () => DB::connection()->getPdo(),
                self::CA_ERROR
            );
        } finally {
            DB::purge('hfl_probe');
            DB::setDefaultConnection($previous);
        }
    }

    public function test_named_mysql_and_mariadb_require_ca(): void
    {
        config(['mysql_tls.required' => true]);

        foreach (['mysql', 'mariadb'] as $driver) {
            $name = 'hfl_' . $driver;

            $this->configure($name, ['driver' => $driver]);

            $this->rejected(
                fn () => DB::connection($name)->getPdo(),
                self::CA_ERROR
            );
        }
    }

    public function test_mysql_url_requires_ca(): void
    {
        config(['mysql_tls.required' => true]);

        $this->configure('hfl_url', [
            'url' => 'mysql://synthetic:synthetic-only'
                . '@127.0.0.1:3306/synthetic_tls_test',
        ]);

        $this->rejected(
            fn () => DB::connection('hfl_url')->getPdo(),
            self::CA_ERROR
        );
    }

    public function test_read_and_write_connections_require_ca(): void
    {
        config(['mysql_tls.required' => true]);

        $this->configure('hfl_split', [
            'read' => ['host' => '127.0.0.2'],
            'write' => ['host' => '127.0.0.1'],
        ]);

        $connection = DB::connection('hfl_split');

        $this->rejected(
            fn () => $connection->getReadPdo(),
            self::CA_ERROR
        );

        $this->rejected(
            fn () => $connection->getPdo(),
            self::CA_ERROR
        );
    }

    public function test_unsafe_tcp_configuration_is_rejected(): void
    {
        config(['mysql_tls.required' => true]);

        $cases = [
            ['host' => 'localhost'],
            ['unix_socket' => '/tmp/synthetic.sock'],
            ['host' => '127.0.0.1;port=3307'],
            ['port' => 70000],
            ['database' => 'synthetic;host=example.invalid'],
        ];

        foreach ($cases as $index => $overrides) {
            $name = 'hfl_unsafe_' . $index;

            $this->configure($name, $overrides);

            $this->rejected(
                fn () => DB::connection($name)->getPdo(),
                self::TCP_ERROR
            );
        }
    }

    public function test_sqlite_remains_compatible(): void
    {
        config([
            'mysql_tls.required' => true,
            'database.connections.hfl_sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        $connection = DB::connection('hfl_sqlite');

        $this->assertSame('sqlite', $connection->getDriverName());
        $this->assertEquals(
            1,
            $connection->selectOne('SELECT 1 AS ok')->ok
        );
    }
}
