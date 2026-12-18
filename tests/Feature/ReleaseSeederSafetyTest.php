<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReleaseSeederSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_operational_environments_reject_both_seeders_before_writes(): void
    {
        foreach (['production', 'staging', 'local'] as $environment) {
            $this->app->instance('env', $environment);
            try {
                foreach ([DatabaseSeeder::class, TestDataSeeder::class] as $seeder) {
                    try {
                        app($seeder)->run();
                        $this->fail('Operational seeder execution was accepted.');
                    } catch (\RuntimeException|\LogicException $e) {
                        $this->assertNotSame('', $e->getMessage());
                    }
                }
            } finally {
                $this->app->instance('env', 'testing');
            }
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_reference_seed_never_creates_a_privileged_user(): void
    {
        app(DatabaseSeeder::class)->run();
        $this->assertDatabaseCount('users', 0);
        $count = DB::table('shipping_modes')->count();
        $this->assertGreaterThan(0, $count);
        app(DatabaseSeeder::class)->run();
        $this->assertDatabaseCount('shipping_modes', $count);
        $this->assertDatabaseCount('users', 0);
    }
}
