<?php

namespace Tests\Feature;

use App\Services\LegacyErpnextDatabaseGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class LegacyErpnextDatabaseGuardTest extends TestCase
{
    private function configureLocal(): void
    {
        $this->app->instance('env', 'local');

        config([
            'mysql_tls.required' => false,
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'database' => 'hfl_logistics_clean',
                'port' => 3306,
                'url' => null,
            ],
            'hfl_erpnext_auto.enabled' => true,
            'erpnext_sync.enabled' => true,
        ]);
    }

    public function test_approved_local_configuration_is_allowed(): void
    {
        $this->configureLocal();

        foreach (['localhost', '127.0.0.1', '::1'] as $host) {
            config(['database.connections.mysql.host' => $host]);

            $this->assertTrue(
                LegacyErpnextDatabaseGuard::allowed()
            );
        }
    }

    public function test_non_local_environments_are_blocked(): void
    {
        $this->configureLocal();

        foreach (['production', 'staging', 'testing'] as $env) {
            $this->app->instance('env', $env);

            $this->assertFalse(
                LegacyErpnextDatabaseGuard::allowed()
            );
        }
    }

    public function test_required_or_invalid_tls_flags_are_blocked(): void
    {
        $this->configureLocal();

        foreach ([true, 'false', 'true', 0, 1, null] as $flag) {
            config(['mysql_tls.required' => $flag]);

            $this->assertFalse(
                LegacyErpnextDatabaseGuard::allowed()
            );
        }
    }

    public function test_unsafe_connection_configurations_are_blocked(): void
    {
        $cases = [
            ['database.default' => 'sqlite'],
            ['database.default' => 'other_mysql'],
            ['database.connections.mysql.driver' => 'sqlite'],
            ['database.connections.mysql.host' => 'remote.example.invalid'],
            ['database.connections.mysql.host' => ['127.0.0.1']],
            ['database.connections.mysql.url' => 'mysql://example.invalid/test'],
            ['database.connections.mysql.read' => ['host' => '127.0.0.1']],
            ['database.connections.mysql.write' => ['host' => '127.0.0.1']],
        ];

        foreach ($cases as $overrides) {
            $this->configureLocal();
            config($overrides);

            $this->assertFalse(
                LegacyErpnextDatabaseGuard::allowed()
            );
        }
    }

    public function test_blocked_commands_do_not_access_database_or_http(): void
    {
        DB::shouldReceive('connection')->never();
        DB::shouldReceive('selectOne')->never();
        DB::shouldReceive('table')->never();

        Http::fake();

        foreach (['production', 'staging', 'local'] as $env) {
            $this->configureLocal();
            $this->app->instance('env', $env);

            config([
                'mysql_tls.required' => $env === 'local',
            ]);

            foreach (['--check', '--dry-run', '--apply'] as $mode) {
                $this->assertSame(
                    1,
                    Artisan::call(
                        'erpnext:sync-operational',
                        [$mode => true]
                    )
                );

                $this->assertStringContainsString(
                    'Legacy ERPNext tools require an approved local database configuration.',
                    Artisan::output()
                );
            }

            foreach (['--init', '--status'] as $mode) {
                $this->assertSame(
                    1,
                    Artisan::call(
                        'erpnext:sync-shipping',
                        [$mode => true]
                    )
                );

                $this->assertStringContainsString(
                    'Legacy ERPNext tools require an approved local database configuration.',
                    Artisan::output()
                );
            }
        }

        Http::assertNothingSent();
    }
}
