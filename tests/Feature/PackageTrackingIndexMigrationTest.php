<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class PackageTrackingIndexMigrationTest extends TestCase
{
    private const FILES = [
        '2026_12_09_130100_add_package_lookup_indexes.php',
        '2026_12_09_130200_add_tracking_event_timeline_index.php',
        '2026_12_09_130300_add_legacy_history_timeline_index.php',
    ];

    private const EXPECTED = [
        'packages' => [
            'hfl12_packages_tracking_number_idx' => ['tracking_number'],
            'hfl12_packages_package_id_idx' => ['package_id'],
            'hfl12_packages_customer_status_idx' => ['customer_id', 'status'],
        ],
        'tracking_events' => [
            'hfl12_tracking_package_event_idx' => ['package_id', 'event_at', 'id'],
        ],
        'legacy_package_history' => [
            'hfl12_legacy_history_row_event_idx' => ['legacy_package_row_id', 'event_at', 'id'],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new RuntimeException('Isolated SQLite fixture required.');
        }

        foreach (array_keys(self::EXPECTED) as $table) {
            if (Schema::hasTable($table)) {
                throw new RuntimeException('Expected empty fixture schema.');
            }
        }

        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->string('tracking_number')->nullable();
            $table->string('package_id')->nullable();
            $table->string('customer_id')->nullable();
            $table->string('status')->nullable();
            $table->index(
                ['customer_id', 'tracking_number', 'status'],
                'existing_package_idx'
            );
        });

        Schema::create('tracking_events', function (Blueprint $table) {
            $table->id();
            $table->string('package_id')->nullable();
            $table->string('event_at')->nullable();
        });

        Schema::create('legacy_package_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_package_row_id')->nullable();
            $table->dateTime('event_at');
            $table->index('legacy_package_row_id', 'existing_history_idx');
        });
    }

    private function migrations(): array
    {
        return array_map(
            fn ($file) => require database_path('migrations/' . $file),
            self::FILES
        );
    }

    private function snapshot(): array
    {
        $result = [];

        foreach (array_keys(self::EXPECTED) as $table) {
            $result[$table] = [
                'indexes' => Schema::getIndexes($table),
                'rows' => DB::table($table)->orderBy('id')->get()->toArray(),
            ];
        }

        return $result;
    }

    public function test_indexes_are_non_unique_and_preserve_records(): void
    {
        $row = [
            'tracking_number' => 'SYNTHETIC-TRACKING',
            'package_id' => 'SYNTHETIC-PACKAGE',
            'customer_id' => 'SYNTHETIC-CUSTOMER',
            'status' => 'Waiting',
        ];

        DB::table('packages')->insert([$row, $row]);

        $before = DB::table('packages')->orderBy('id')->get()->toArray();

        foreach ($this->migrations() as $migration) {
            $migration->up();
        }

        foreach (self::EXPECTED as $table => $definitions) {
            $indexes = array_column(
                Schema::getIndexes($table), null, 'name'
            );

            foreach ($definitions as $name => $columns) {
                $this->assertArrayHasKey($name, $indexes);
                $this->assertSame($columns, $indexes[$name]['columns']);
                $this->assertFalse($indexes[$name]['unique']);
            }
        }

        $this->assertEquals(
            $before, DB::table('packages')->orderBy('id')->get()->toArray()
        );

        DB::table('packages')->insert($row);
        $this->assertDatabaseCount('packages', 3);
    }

    public function test_rollback_preserves_original_schema_and_data(): void
    {
        DB::table('tracking_events')->insert([
            'package_id' => '1',
            'event_at' => '2026-12-09 12:00:00',
        ]);

        $before = $this->snapshot();
        $migrations = $this->migrations();

        foreach ($migrations as $migration) {
            $migration->up();
        }

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_existing_coverage_blocks_migration_before_changes(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->index(
                ['tracking_number', 'id'], 'existing_tracking_probe'
            );
        });

        $before = $this->snapshot();

        try {
            $this->migrations()[0]->up();
            $this->fail('Existing coverage was not detected.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'Existing index coverage detected; review required.',
                $e->getMessage()
            );
        }

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_reserved_name_conflict_blocks_migration(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->index('status', 'hfl12_packages_tracking_number_idx');
        });

        $before = $this->snapshot();

        try {
            $this->migrations()[0]->up();
            $this->fail('Reserved index conflict accepted.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'Reserved index name already exists; review required.',
                $e->getMessage()
            );
        }

        $this->assertEquals($before, $this->snapshot());
    }
}
