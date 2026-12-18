<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckCustomerReferenceIntegrity extends Command
{
    protected $signature = 'hfl:customer-integrity
        {--isolated-copy : Confirm this is an isolated database copy}';

    protected $description = 'Read-only customer ID and reference preflight for isolated database copies';

    private const LEGACY_MIGRATION = '2026_09_22_110000_standardize_hfl_customer_ids';

    private const REQUIRED_REFERENCES = [
        'packages', 'quotations', 'invoices', 'payments', 'incomes',
    ];

    private const OPTIONAL_REFERENCES = ['notifications', 'deliveries'];

    public function handle(): int
    {
        if (!$this->option('isolated-copy') || !app()->environment(['local', 'testing', 'staging'])) {
            $this->error('Refused: an explicitly confirmed isolated copy and non-production APP_ENV are required.');
            return self::FAILURE;
        }

        $this->line('Customer reference integrity preflight (READ ONLY).');

        try {
            return $this->inspect();
        } catch (\Throwable) {
            // Avoid emitting SQL, identifiers or connection credentials.
            $this->error('Preflight could not complete. Review isolated schema and connection permissions.');
            return self::FAILURE;
        }
    }

    private function inspect(): int
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (!in_array($driver, ['mysql', 'sqlite'], true) || $connection->getTablePrefix() !== '') {
            $this->error('Unsupported database driver or table prefix.');
            return self::FAILURE;
        }

        if (!Schema::hasColumns('migrations', ['migration'])
            || !DB::table('migrations')->where('migration', self::LEGACY_MIGRATION)->exists()) {
            $this->error('NO-GO: historical customer-ID migration is not recorded. Do not run it on populated data without a reviewed upgrade plan.');
            return self::FAILURE;
        }

        if (!Schema::hasColumns('customers', ['id', 'customer_id'])) {
            $this->error('NO-GO: required customers schema missing.');
            return self::FAILURE;
        }

        $blocked = false;
        $invalid = DB::table('customers')->where(function ($query) {
            $query->whereNull('customer_id')
                ->orWhereRaw('TRIM(customer_id) = ?', [''])
                ->orWhereRaw('LENGTH(customer_id) <> LENGTH(TRIM(customer_id))')
                ->orWhereRaw('SUBSTR(customer_id, 1, 16) = ?', ['__HFL_MIGRATING_']);
        })->count();

        $this->line('Customers with invalid or temporary IDs: ' . $invalid);
        $blocked = $invalid > 0;

        $duplicate = DB::table('customers')->whereNotNull('customer_id')
            ->groupBy('customer_id')->havingRaw('COUNT(*) > 1')->exists();
        $this->line('Duplicate customer IDs under database collation: ' . ($duplicate ? 'YES' : 'NO'));
        $blocked = $blocked || $duplicate;

        $cast = $driver === 'mysql' ? 'BINARY' : 'BLOB';
        foreach (array_merge(self::REQUIRED_REFERENCES, self::OPTIONAL_REFERENCES) as $table) {
            if (!Schema::hasColumns($table, ['customer_id'])) {
                if (in_array($table, self::REQUIRED_REFERENCES, true)) {
                    $this->error('Required reference column missing: ' . $table);
                    $blocked = true;
                } else {
                    $this->line($table . ': optional reference column not present');
                }
                continue;
            }

            // The equality predicate can use the customer ID index; the exact
            // byte comparison rejects aliases accepted by insensitive collations.
            $orphans = DB::table($table . ' as r')
                ->whereNotNull('r.customer_id')
                ->whereRaw('LENGTH(r.customer_id) > 0')
                ->whereNotExists(function ($query) use ($cast) {
                    $query->selectRaw('1')->from('customers as c')
                        ->whereColumn('c.customer_id', 'r.customer_id')
                        ->whereRaw("CAST(c.customer_id AS {$cast}) = CAST(r.customer_id AS {$cast})");
                })->count();

            $this->line($table . ' unmatched nonempty references: ' . $orphans);
            $blocked = $blocked || $orphans > 0;
        }

        $this->line('No customer identifiers or individual records are printed.');
        $this->line('Existing wrong-owner links with valid IDs cannot be detected without a trusted historical mapping.');
        $this->line('No schema changes or data repairs performed.');

        if ($blocked) {
            $this->error('NO-GO: customer references require reconciliation.');
            return self::FAILURE;
        }

        $this->info('PASS: scoped reference checks only; not a deployment approval.');
        return self::SUCCESS;
    }
}
