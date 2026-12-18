<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FinanceIndexMigrationTest extends TestCase
{
    private const DEFINITIONS = [
        [
            '2026_12_09_130400_add_invoice_customer_date_index.php',
            'invoices',
            'hfl12_invoices_customer_created_idx',
            ['customer_id', 'created_at'],
        ],
        [
            '2026_12_09_130500_add_payment_customer_date_index.php',
            'payments',
            'hfl12_payments_customer_paid_idx',
            ['customer_id', 'paid_at'],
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
            throw new \RuntimeException('Isolated SQLite required.');
        }

        foreach (self::DEFINITIONS as [$file, $table, $index, $columns]) {
            if (Schema::hasTable($table)) {
                throw new \RuntimeException('Expected empty fixture.');
            }

            Schema::create($table, function (Blueprint $t) use ($columns) {
                $t->id();
                $t->string($columns[0])->nullable();
                $t->string($columns[1])->nullable();
                $t->index($columns[0], 'existing_'.$t->getTable().'_idx');
            });

            DB::table($table)->insert([
                $columns[0] => '1',
                $columns[1] => '2026-12-10',
            ]);
        }
    }

    private function indexes(string $table): array
    {
        $indexes = array_column(Schema::getIndexes($table), null, 'name');
        ksort($indexes);

        return $indexes;
    }

    public function test_indexes_preserve_records_and_rollback(): void
    {
        foreach (self::DEFINITIONS as [$file, $table, $index, $columns]) {
            $before = $this->indexes($table);
            $rows = DB::table($table)->get()->toJson();

            $migration = require database_path('migrations/'.$file);
            $migration->up();

            $actual = $this->indexes($table);

            $this->assertSame($columns, $actual[$index]['columns']);
            $this->assertFalse($actual[$index]['unique']);

            unset($actual[$index]);

            $this->assertSame($before, $actual);
            $this->assertSame($rows, DB::table($table)->get()->toJson());

            $migration->down();

            $this->assertSame($before, $this->indexes($table));
            $this->assertSame($rows, DB::table($table)->get()->toJson());
        }
    }

    public function test_existing_index_coverage_is_rejected(): void
    {
        Schema::table('invoices', function (Blueprint $t) {
            $t->index(
                ['customer_id', 'created_at'],
                'existing_invoice_coverage'
            );
        });

        $migration = require database_path(
            'migrations/'.self::DEFINITIONS[0][0]
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Existing index coverage detected');

        $migration->up();
    }
}
