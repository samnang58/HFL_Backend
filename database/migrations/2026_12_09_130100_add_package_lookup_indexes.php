<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'packages';

    private const INDEXES = [
        'hfl12_packages_tracking_number_idx' => ['tracking_number'],
        'hfl12_packages_package_id_idx' => ['package_id'],
        'hfl12_packages_customer_status_idx' => ['customer_id', 'status'],
    ];

    private function inspect(): array
    {
        $driver = DB::connection()->getDriverName();

        if (
            !in_array($driver, ['mysql', 'sqlite'], true)
            || DB::connection()->getTablePrefix() !== ''
            || !Schema::hasTable(self::TABLE)
        ) {
            throw new RuntimeException('Unsupported index migration schema.');
        }

        foreach (self::INDEXES as $columns) {
            if (!Schema::hasColumns(self::TABLE, $columns)) {
                throw new RuntimeException('Required index columns missing.');
            }
        }

        return Schema::getIndexes(self::TABLE);
    }

    public function up(): void
    {
        $existing = $this->inspect();

        foreach (self::INDEXES as $name => $columns) {
            foreach ($existing as $index) {
                if (strcasecmp($index['name'], $name) === 0) {
                    throw new RuntimeException(
                        'Reserved index name already exists; review required.'
                    );
                }

                if (
                    array_slice($index['columns'], 0, count($columns))
                    === $columns
                ) {
                    throw new RuntimeException(
                        'Existing index coverage detected; review required.'
                    );
                }
            }
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            $clauses = [];

            foreach (self::INDEXES as $name => $columns) {
                $quoted = array_map(
                    fn ($column) => "`$column`", $columns
                );

                $clauses[] = "ADD INDEX `$name` ("
                    . implode(', ', $quoted) . ')';
            }

            DB::statement(
                'ALTER TABLE `' . self::TABLE . '` '
                . implode(', ', $clauses)
            );

            return;
        }

        DB::transaction(function () {
            Schema::table(self::TABLE, function (Blueprint $table) {
                foreach (self::INDEXES as $name => $columns) {
                    $table->index($columns, $name);
                }
            });
        });
    }

    public function down(): void
    {
        $existing = array_column($this->inspect(), null, 'name');

        foreach (self::INDEXES as $name => $columns) {
            $index = $existing[$name] ?? null;

            if (
                !$index
                || $index['unique']
                || $index['primary']
                || $index['columns'] !== $columns
            ) {
                throw new RuntimeException(
                    'Unexpected rollback index definition.'
                );
            }

            if (DB::connection()->getDriverName() === 'mysql') {
                $parts = DB::connection()->selectFromWriteConnection(
                    'SELECT COLUMN_NAME AS col
                     FROM information_schema.statistics
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = ?
                       AND INDEX_NAME = ?
                       AND NON_UNIQUE = 1
                       AND SUB_PART IS NULL
                       AND INDEX_TYPE = ?
                       AND IS_VISIBLE = ?
                       AND COLLATION = ?
                     ORDER BY SEQ_IN_INDEX',
                    [self::TABLE, $name, 'BTREE', 'YES', 'A']
                );

                if (array_column($parts, 'col') !== $columns) {
                    throw new RuntimeException(
                        'Unexpected MySQL rollback index definition.'
                    );
                }
            } else {
                $matches = array_filter(
                    DB::select(
                        'PRAGMA index_list("' . self::TABLE . '")'
                    ),
                    fn ($row) => $row->name === $name
                        && (int) $row->partial === 0
                        && $row->origin === 'c'
                );

                if (count($matches) !== 1) {
                    throw new RuntimeException(
                        'Unexpected SQLite rollback index definition.'
                    );
                }
            }
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            $clauses = array_map(
                fn ($name) => "DROP INDEX `$name`",
                array_keys(self::INDEXES)
            );

            DB::statement(
                'ALTER TABLE `' . self::TABLE . '` '
                . implode(', ', $clauses)
            );

            return;
        }

        DB::transaction(function () {
            Schema::table(self::TABLE, function (Blueprint $table) {
                foreach (array_keys(self::INDEXES) as $name) {
                    $table->dropIndex($name);
                }
            });
        });
    }
};
