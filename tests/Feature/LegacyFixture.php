<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Deliberately inconsistent legacy rows may exist only in a rolled-back SQLite test. */
trait LegacyFixture
{
    private function assertIsolatedLegacyFixture(): void
    {
        $db = DB::connection();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', $db->getDriverName());
        $this->assertSame(':memory:', $db->getDatabaseName());
        $this->assertGreaterThan(0, $db->transactionLevel());
        $this->assertSame(1, (int) $db->selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function deferForeignKeysForLegacyFixture(): void
    {
        $this->assertIsolatedLegacyFixture();
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }

    /** Prove the current CHECK rejects a legacy invoice reference before staging it. */
    protected function insertLegacyPayment(array $payment): void
    {
        $this->assertIsolatedLegacyFixture();
        $db = DB::connection();
        $this->assertSame(0, (int) $db->selectOne('PRAGMA ignore_check_constraints')->ignore_check_constraints);

        try {
            DB::table('payments')->insert($payment);
            $this->fail('Noncanonical legacy payment unexpectedly satisfied the current schema.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('CHECK constraint failed: invoice_id', $e->getMessage());
        }

        // Model the legacy row for the defensive application query. Immediately restore
        // normal CHECK enforcement; no application code runs while it is suspended.
        try {
            $db->statement('PRAGMA ignore_check_constraints = ON');
            DB::table('payments')->insert($payment);
        } finally {
            $db->statement('PRAGMA ignore_check_constraints = OFF');
        }
        $this->assertSame(0, (int) $db->selectOne('PRAGMA ignore_check_constraints')->ignore_check_constraints);
    }
}
