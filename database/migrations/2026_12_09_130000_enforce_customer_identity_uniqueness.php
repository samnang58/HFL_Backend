<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'customer_id' => 'hfl12_customers_customer_id_unique',
        'username' => 'hfl12_customers_username_unique',
    ];

    private function guard(): void
    {
        if (
            !in_array(DB::connection()->getDriverName(), ['mysql', 'sqlite'], true)
            || DB::connection()->getTablePrefix() !== ''
            || !Schema::hasColumns('customers', ['id', 'customer_id', 'username'])
        ) {
            throw new RuntimeException('Unsupported customer identity schema.');
        }
    }

    private function fullUniqueIndexes(string $column): array
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return array_map(
                fn ($row) => $row->index_name,
                DB::select(
                    'SELECT INDEX_NAME AS index_name
                     FROM information_schema.statistics
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = ?
                       AND NON_UNIQUE = 0
                     GROUP BY INDEX_NAME
                     HAVING COUNT(*) = 1
                       AND SUM(CASE WHEN COLUMN_NAME = ?
                           AND SUB_PART IS NULL
                           THEN 1 ELSE 0 END) = 1',
                    ['customers', $column]
                )
            );
        }

        $partial = [];

        foreach (DB::select('PRAGMA index_list("customers")') as $index) {
            if ((int) $index->partial === 1) {
                $partial[] = $index->name;
            }
        }

        return array_values(array_map(
            fn ($index) => $index['name'],
            array_filter(
                Schema::getIndexes('customers'),
                fn ($index) => $index['unique']
                    && $index['columns'] === [$column]
                    && !in_array($index['name'], $partial, true)
            )
        ));
    }

    public function up(): void
    {
        $this->guard();

        $existingNames = array_column(
            Schema::getIndexes('customers'),
            'name'
        );

        foreach (self::INDEXES as $name) {
            if (in_array($name, $existingNames, true)) {
                throw new RuntimeException(
                    'Reserved customer identity index already exists; review required.'
                );
            }
        }

        foreach (self::INDEXES as $column => $name) {
            if (
                DB::table('customers')
                    ->whereNotNull($column)
                    ->select($column)
                    ->groupBy($column)
                    ->havingRaw('COUNT(*) > 1')
                    ->exists()
            ) {
                throw new RuntimeException(
                    'Duplicate customer identity detected: ' . $column . '.'
                );
            }
        }

        if (
            DB::table('customers as a')
                ->join('customers as b', 'a.username', '=', 'b.customer_id')
                ->whereColumn('a.id', '<>', 'b.id')
                ->exists()
        ) {
            throw new RuntimeException(
                'Cross-account customer identity collision detected.'
            );
        }

        $missing = [];

        foreach (self::INDEXES as $column => $name) {
            if ($this->fullUniqueIndexes($column) === []) {
                $missing[$column] = $name;
            }
        }

        if ($missing === []) {
            return;
        }

        try {
            if (DB::connection()->getDriverName() === 'mysql') {
                $clauses = [];

                foreach ($missing as $column => $name) {
                    $clauses[] = "ADD UNIQUE INDEX `$name` (`$column`)";
                }

                DB::statement(
                    'ALTER TABLE `customers` ' . implode(', ', $clauses)
                );
            } else {
                DB::transaction(function () use ($missing) {
                    Schema::table('customers', function (Blueprint $table) use ($missing) {
                        foreach ($missing as $column => $name) {
                            $table->unique($column, $name);
                        }
                    });
                });
            }
        } catch (QueryException) {
            throw new RuntimeException(
                'Customer identity index creation failed; review required.'
            );
        }
    }

    public function down(): void
    {
        $this->guard();

        $existingNames = array_column(
            Schema::getIndexes('customers'),
            'name'
        );

        $remove = [];

        foreach (self::INDEXES as $column => $name) {
            if (!in_array($name, $existingNames, true)) {
                continue;
            }

            if (!in_array($name, $this->fullUniqueIndexes($column), true)) {
                throw new RuntimeException(
                    'Unexpected customer identity index definition.'
                );
            }

            $remove[] = $name;
        }

        if ($remove === []) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE `customers` ' . implode(', ', array_map(
                    fn ($name) => "DROP INDEX `$name`",
                    $remove
                ))
            );
        } else {
            DB::transaction(function () use ($remove) {
                Schema::table('customers', function (Blueprint $table) use ($remove) {
                    foreach ($remove as $name) {
                        $table->dropUnique($name);
                    }
                });
            });
        }
    }
};
