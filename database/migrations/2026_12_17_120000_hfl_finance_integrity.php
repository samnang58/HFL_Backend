<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public $withinTransaction = false;

    private const LINKS = [
        'incomes' => [
            'payment_id' => ['payments', 'id'],
            'invoice_id' => ['invoices', 'id'],
            'customer_id' => ['customers', 'customer_id'],
        ],
        'quotations' => ['customer_id' => ['customers', 'customer_id']],
        'telegram_customer_links' => ['customer_id' => ['customers', 'customer_id']],
    ];
    private const UNIQUE = 'hfl17_income_payment_unique';

    private function driver(): string
    {
        $driver = DB::connection()->getDriverName();
        if (!in_array($driver, ['mysql', 'sqlite'], true) || DB::connection()->getTablePrefix() !== '') {
            throw new RuntimeException('Use the HFL MySQL or SQLite schema without prefixes.');
        }
        return $driver;
    }

    // Independent rehearsal/preflight: never edit or merge existing rows.
    public function inspectData(): void
    {
        $cast = $this->driver() === 'mysql' ? 'BINARY' : 'BLOB';
        foreach (self::LINKS as $table => $links) {
            foreach ($links as $field => [$parent, $key]) {
                if (DB::selectOne("SELECT c.id FROM $table c LEFT JOIN $parent p ON c.$field=p.$key
                    WHERE c.$field IS NOT NULL AND (p.id IS NULL OR length(c.$field)=0
                    OR CAST(c.$field AS $cast) <> CAST(p.$key AS $cast)) LIMIT 1")) {
                    throw new RuntimeException("Review link $table.$field");
                }
            }
        }
        if (DB::selectOne('SELECT payment_id FROM incomes WHERE payment_id IS NOT NULL GROUP BY payment_id HAVING COUNT(*)>1 LIMIT 1')) {
            throw new RuntimeException('Review duplicate incomes.payment_id');
        }
        $diff = static fn ($a,$b) => "(($a IS NULL) <> ($b IS NULL) OR CAST($a AS $cast) <> CAST($b AS $cast))";
        if (DB::selectOne('SELECT i.id FROM incomes i JOIN payments p ON i.payment_id=p.id WHERE '
            .$diff('i.invoice_id','p.invoice_id').' OR '.$diff('i.customer_id','p.customer_id')
            .' OR i.amount<>p.amount OR i.amount IS NULL OR p.amount IS NULL OR i.is_test<>p.is_test LIMIT 1')) {
            throw new RuntimeException('Review payment-linked income mismatch');
        }
        if (DB::selectOne('SELECT i.id FROM incomes i JOIN invoices p ON i.invoice_id=p.id WHERE '
            .$diff('i.customer_id','p.customer_id').' OR i.is_test<>p.is_test LIMIT 1')) {
            throw new RuntimeException('Review invoice-linked income mismatch');
        }
        if (DB::selectOne('SELECT i.id FROM incomes i WHERE i.payment_id IS NOT NULL AND i.invoice_id IS NULL LIMIT 1')) {
            throw new RuntimeException('Review payment-linked income without invoice');
        }
    }

    private function ensureNewConstraints(): void
    {
        // Fail closed on drift (including a partial MySQL DDL run).
        foreach (self::LINKS as $table => $links) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                if (array_intersect($fk['columns'], array_keys($links))) {
                    throw new RuntimeException("Review existing or partially applied constraint on $table");
                }
            }
        }
        foreach (Schema::getIndexes('incomes') as $index) {
            if ($index['name'] === self::UNIQUE || ($index['unique'] && $index['columns'] === ['payment_id'])) {
                throw new RuntimeException('Review existing payment income index');
            }
        }
    }

    public function up(): void
    {
        $driver = $this->driver();
        if (DB::transactionLevel()) throw new RuntimeException('Run outside enclosing transactions.');
        $this->ensureNewConstraints();
        if ($driver === 'mysql') {
            if ((int) DB::scalar('SELECT @@FOREIGN_KEY_CHECKS') !== 1) throw new RuntimeException('Enable foreign keys.');
            $this->inspectData();
            // Check expected types/collations across all planned links before DDL.
            foreach (self::LINKS as $table => $links) {
                foreach ($links as $column => [$parent, $key]) {
                    $c = DB::selectOne('SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE
                        FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$table,$column]);
                    $p = DB::selectOne('SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME
                        FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$parent,$key]);
                    if (!$c || !$p) throw new RuntimeException("Missing schema $table.$column");
                    if ($key === 'id') {
                        if ($c->COLUMN_TYPE !== 'varchar(255)' || $c->IS_NULLABLE !== 'YES' || $p->COLUMN_TYPE !== 'bigint unsigned') {
                            throw new RuntimeException("Review numeric ID types $table.$column");
                        }
                    } elseif ($c->COLUMN_TYPE !== $p->COLUMN_TYPE || $c->CHARACTER_SET_NAME !== $p->CHARACTER_SET_NAME
                        || $c->COLLATION_NAME !== $p->COLLATION_NAME) {
                        throw new RuntimeException("Review customer ID types $table.$column");
                    }
                }
            }
            // MySQL DDL commits per table. Take a verified backup and quiesce writers before running.
            foreach (self::LINKS as $table => $links) {
                $parts = [];
                foreach ($links as $column => [$parent,$key]) {
                    if ($key === 'id') $parts[] = "MODIFY $column BIGINT UNSIGNED NULL";
                    $parts[] = "ADD CONSTRAINT hfl17_{$table}_{$column} FOREIGN KEY ($column)
                        REFERENCES $parent ($key) ON DELETE RESTRICT ON UPDATE RESTRICT";
                }
                if ($table === 'incomes') $parts[] = 'ADD UNIQUE INDEX '.self::UNIQUE.' (payment_id)';
                DB::statement("ALTER TABLE $table ".implode(', ', $parts));
            }
            return;
        }

        if ((int) DB::scalar('PRAGMA foreign_keys') !== 1) throw new RuntimeException('Enable SQLite foreign keys.');
        // SQLite requires a table rebuild for added FK constraints. Retain original
        // definitions, indexes, triggers and sequence counters; validate before commit.
        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () {
                $this->inspectData();
                foreach (self::LINKS as $table => $links) $this->sqliteRebuild($table, $links);
                if (DB::select('PRAGMA foreign_key_check') || DB::scalar('PRAGMA integrity_check') !== 'ok') {
                    throw new RuntimeException('SQLite integrity verification failed.');
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function sqliteRebuild(string $table, array $links): void
    {
        $sql = DB::scalar("SELECT sql FROM sqlite_master WHERE type='table' AND name=?", [$table]);
        if (!is_string($sql) || !str_contains($sql,'(')) throw new RuntimeException('Unexpected table definition');
        $body = trim(substr($sql,strpos($sql,'(')));
        if (!str_ends_with($body,')')) throw new RuntimeException('Unexpected table options');
        $body = substr($body,0,-1);
        $seq = DB::table('sqlite_sequence')->where('name',$table)->value('seq');
        $objects = DB::select("SELECT sql FROM sqlite_master WHERE tbl_name=? AND type IN ('index','trigger') AND sql IS NOT NULL", [$table]);
        $tmp = 'hfl17_'.$table;
        if (Schema::hasTable($tmp)) throw new RuntimeException('Unexpected temporary table');
        foreach ($links as $column => [$parent,$key]) {
            if ($key === 'id') {
                // Retain TEXT references on SQLite, but reject aliases like '0001'.
                $body .= ", CHECK ($column IS NULL OR (CAST($column AS INTEGER)>0 AND CAST(CAST($column AS INTEGER) AS TEXT) IS $column))";
            }
            $body .= ", FOREIGN KEY ($column) REFERENCES $parent ($key) ON DELETE RESTRICT ON UPDATE RESTRICT";
        }
        DB::statement("CREATE TABLE $tmp ".$body.')');
        $fields = [];
        foreach (Schema::getColumnListing($table) as $field) {
            if (!preg_match('/^[A-Za-z0-9_]+$/D',$field)) throw new RuntimeException('Unexpected column');
            $fields[] = '"'.$field.'"';
        }
        $list = implode(', ', $fields);
        DB::statement("INSERT INTO $tmp ($list) SELECT $list FROM $table");
        DB::statement("DROP TABLE $table");
        DB::statement("ALTER TABLE $tmp RENAME TO $table");
        foreach ($objects as $object) DB::statement($object->sql);
        if ($seq !== null) DB::table('sqlite_sequence')->updateOrInsert(['name'=>$table],['seq'=>$seq]);
        if ($table === 'incomes') DB::statement('CREATE UNIQUE INDEX '.self::UNIQUE.' ON incomes(payment_id)');
    }

    public function down(): void
    {
        throw new RuntimeException('Recover the verified pre-migration snapshot with matching application code.');
    }
};
