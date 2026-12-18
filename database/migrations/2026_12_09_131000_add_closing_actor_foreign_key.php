<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'financial_closing_audits';
    private const COLUMN = 'performed_by';
    private const FK = 'hfl12_closing_actor_fk';
    private const IDX = 'hfl12_closing_actor_idx';

    public function up(): void
    {
        $table = self::TABLE;
        $column = self::COLUMN;

        if (DB::table($table)
            ->whereNotNull($column)
            ->whereNotExists(function ($query) use ($table, $column) {
                $query->selectRaw('1')->from('users')
                    ->whereColumn('users.id', $table.'.'.$column);
            })->exists()) {
            throw new RuntimeException(
                'Orphan finance actor references: '.$table.'.'.$column
            );
        }

        foreach (Schema::getForeignKeys($table) as $fk) {
            if ($fk['name'] === self::FK
                || in_array($column, $fk['columns'], true)) {
                throw new RuntimeException(
                    'Existing foreign key requires review.'
                );
            }
        }

        foreach (Schema::getIndexes($table) as $index) {
            if ($index['name'] === self::IDX
                || ($index['columns'][0] ?? null) === $column) {
                throw new RuntimeException(
                    'Existing actor index requires review.'
                );
            }
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement(
                "ALTER TABLE `$table` ADD INDEX `".self::IDX.
                "` (`$column`), ADD CONSTRAINT `".self::FK.
                "` FOREIGN KEY (`$column`) REFERENCES `users` (`id`)".
                " ON DELETE RESTRICT ON UPDATE RESTRICT"
            );
        } elseif ($driver === 'sqlite') {
            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->index($column, self::IDX);
                $t->foreign($column, self::FK)
                    ->references('id')->on('users')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        } else {
            throw new RuntimeException('Unsupported migration driver.');
        }
    }

    public function down(): void
    {
        $table = self::TABLE;
        $column = self::COLUMN;
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement(
                "ALTER TABLE `$table` DROP FOREIGN KEY `".self::FK.
                "`, DROP INDEX `".self::IDX."`"
            );
        } elseif ($driver === 'sqlite') {
            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->dropForeign([$column]);
            });
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(self::IDX);
            });
        } else {
            throw new RuntimeException('Unsupported migration driver.');
        }
    }
};
