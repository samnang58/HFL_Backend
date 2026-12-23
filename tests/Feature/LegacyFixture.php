<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Deliberately inconsistent legacy rows may exist only in a rolled-back SQLite test. */
trait LegacyFixture
{
    protected function deferForeignKeysForLegacyFixture(): void
    {
        $db = DB::connection();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', $db->getDriverName());
        $this->assertSame(':memory:', $db->getDatabaseName());
        $this->assertGreaterThan(0, $db->transactionLevel());
        $this->assertSame(1, (int) $db->selectOne('PRAGMA foreign_keys')->foreign_keys);
        $db->statement('PRAGMA defer_foreign_keys = ON');
    }
}
