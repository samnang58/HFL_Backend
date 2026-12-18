<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public $withinTransaction = false;

    private const DATES = [
        'customers' => ['registration_date'],
        'pricings' => ['effective_date', 'expiry_date'],
        'shipments' => ['departure_date', 'eta', 'actual_arrival'],
        'packages' => ['shipping_date', 'eta'],
        'expenses' => ['expense_date'],
        'quotations' => ['valid_until'],
        'invoices' => ['due_date'],
    ];

    private const LINKS = [
        'packages' => ['customer_id' => ['customers','customer_id']],
        'invoices' => ['customer_id' => ['customers','customer_id'], 'quotation_id' => ['quotations','id']],
        'payments' => ['customer_id' => ['customers','customer_id'], 'invoice_id' => ['invoices','id']],
        'hfl_china_inbox' => ['customer_pk' => ['customers','id'], 'photo_package_id' => ['packages','id']],
    ];

    public function inspectData(): void
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';
        if ((!$mysql && DB::connection()->getDriverName() !== 'sqlite') || DB::connection()->getTablePrefix() !== '') {
            throw new RuntimeException('Use the HFL MySQL or SQLite schema without prefixes.');
        }
        foreach (self::DATES as $table => $columns) {
            foreach (DB::table($table)->select(['id', ...$columns])->lazyById(500) as $row) {
                foreach ($columns as $column) {
                    $v = $row->$column;
                    if ($v === null) continue;
                    if ($column === 'expense_date' && strlen($v) === 19 && str_ends_with($v, ' 00:00:00')) {
                        $v = substr($v, 0, 10);
                    }
                    if (!preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $v, $m)
                        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                        throw new RuntimeException("Review date $table.$column at row ".$row->id);
                    }
                }
            }
        }
        $cast = $mysql ? 'BINARY' : 'BLOB';
        foreach (self::LINKS as $table => $links) {
            foreach ($links as $column => [$parent, $target]) {
                $extra = in_array($column, ['invoice_id','quotation_id'], true)
                    ? " OR CAST(c.customer_id AS $cast) <> CAST(p.customer_id AS $cast)
                       OR (c.customer_id IS NULL) <> (p.customer_id IS NULL)" : '';
                $row = DB::selectOne("SELECT c.id FROM $table c LEFT JOIN $parent p ON c.$column = p.$target
                    WHERE c.$column IS NOT NULL AND (p.id IS NULL OR length(c.$column)=0
                    OR CAST(c.$column AS $cast) <> CAST(p.$target AS $cast) $extra) LIMIT 1");
                if ($row) throw new RuntimeException("Review link $table.$column at row ".$row->id);
            }
        }
        if (DB::selectOne("SELECT i.id FROM hfl_china_inbox i JOIN packages p ON p.id=i.photo_package_id
            JOIN customers c ON c.id=i.customer_pk WHERE p.customer_id IS NULL OR c.customer_id IS NULL
            OR CAST(c.customer_id AS $cast) <> CAST(p.customer_id AS $cast) LIMIT 1")) {
            throw new RuntimeException('Photo package belongs to another customer.');
        }
    }

    public function up(): void
    {
        if (DB::transactionLevel()) throw new RuntimeException('Run migration outside enclosing transactions.');
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::enableForeignKeyConstraints();
            try {
                Schema::disableForeignKeyConstraints();
                DB::transaction(function () {
                    $this->inspectData();
                    foreach (array_keys(self::DATES + self::LINKS) as $table) $this->sqliteTable($table);
                    if (DB::select('PRAGMA foreign_key_check') || DB::scalar('PRAGMA integrity_check') !== 'ok') {
                        throw new RuntimeException('SQLite verification failed.');
                    }
                });
            } finally {
                Schema::enableForeignKeyConstraints();
            }
            return;
        }

        $this->inspectData();
        if ((int)DB::scalar('SELECT @@FOREIGN_KEY_CHECKS') !== 1) throw new RuntimeException('Enable foreign keys.');
        // MySQL commits DDL per table. Check every definition before issuing the first ALTER.
        $plan = [];
        foreach (array_keys(self::DATES + self::LINKS) as $table) {
            $parts = [];
            foreach (self::DATES[$table] ?? [] as $column) {
                if (Schema::getColumnType($table, $column) !== 'date') $parts[] = "MODIFY $column DATE NULL";
            }
            foreach (self::LINKS[$table] ?? [] as $column => [$parent,$target]) {
                $name = "hfl16_{$table}_{$column}";
                foreach (Schema::getForeignKeys($table) as $key) {
                    if (!in_array($column, $key['columns'], true)) continue;
                    if ($key['columns'] === [$column] && $key['foreign_table'] === $parent
                        && $key['foreign_columns'] === [$target]
                        && in_array(strtolower($key['on_delete']), ['restrict','no action'], true)
                        && in_array(strtolower($key['on_update']), ['restrict','no action'], true)) continue 2;
                    throw new RuntimeException("Review existing constraint $table.$column");
                }
                if (in_array($column, ['invoice_id','quotation_id'], true)) {
                    $parts[] = "MODIFY $column BIGINT UNSIGNED NULL";
                }
                $parts[] = "ADD CONSTRAINT $name FOREIGN KEY ($column) REFERENCES $parent ($target) ON DELETE RESTRICT ON UPDATE RESTRICT";
            }
            if ($parts) $plan[] = "ALTER TABLE $table ".implode(', ', $parts);
        }
        foreach ($plan as $sql) DB::statement($sql);
    }

    private function sqliteTable(string $table): void
    {
        // Preserve existing CHECK clauses, indexes, triggers and high-water marks.
        $sql = DB::scalar("SELECT sql FROM sqlite_master WHERE type='table' AND name=?", [$table]);
        $seq = DB::table('sqlite_sequence')->where('name', $table)->value('seq');
        $objects = DB::select("SELECT sql FROM sqlite_master WHERE tbl_name=? AND type IN ('index','trigger') AND sql IS NOT NULL", [$table]);
        $tmp = 'hfl16_'.$table;
        $body = trim(substr($sql, strpos($sql, '(')));
        if (!str_ends_with($body, ')')) throw new RuntimeException("Review SQLite schema $table");
        $body = substr($body, 0, -1);
        foreach (self::DATES[$table] ?? [] as $column) {
            $body = preg_replace('/([(,]\s*["`]?'.$column.'["`]?\s+)(varchar(?:\(255\))?|text|date)(?=\s|,|$)/i', '${1}date', $body, -1, $count);
            if ($count !== 1) throw new RuntimeException("Review SQLite type $table.$column");
            $body .= ", CHECK ($column IS NULL OR (length($column)=10 AND substr($column,1,4)>='1000' AND date($column,'+0 days') IS $column))";
        }
        foreach (self::LINKS[$table] ?? [] as $column => [$parent,$target]) {
            if (in_array($column, ['invoice_id','quotation_id'], true)) {
                $body .= ", CHECK ($column IS NULL OR (CAST($column AS INTEGER)>0 AND CAST(CAST($column AS INTEGER) AS TEXT) IS $column))";
            }
            $body .= ", FOREIGN KEY ($column) REFERENCES $parent ($target) ON DELETE RESTRICT ON UPDATE RESTRICT";
        }
        DB::statement("CREATE TABLE $tmp ".$body.')');
        $fields = [];
        foreach (Schema::getColumnListing($table) as $field) {
            if (!preg_match('/^[A-Za-z0-9_]+$/D', $field)) throw new RuntimeException('Review SQLite column');
            $fields[] = $field === 'expense_date' ? 'substr(expense_date,1,10)' : '"'.$field.'"';
        }
        DB::statement("INSERT INTO $tmp SELECT ".implode(', ', $fields)." FROM $table");
        DB::statement("DROP TABLE $table");
        DB::statement("ALTER TABLE $tmp RENAME TO $table");
        foreach ($objects as $object) DB::statement($object->sql);
        if ($seq !== null) DB::table('sqlite_sequence')->updateOrInsert(['name'=>$table], ['seq'=>$seq]);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-migration snapshot with matching application code.');
    }
};
