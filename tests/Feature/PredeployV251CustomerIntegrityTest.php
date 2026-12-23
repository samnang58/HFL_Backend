<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PredeployV251CustomerIntegrityTest extends TestCase
{
    use RefreshDatabase, LegacyFixture;

    public function test_explicit_isolated_copy_confirmation_is_required(): void
    {
        $this->artisan('hfl:customer-integrity')
            ->expectsOutput('Refused: an explicitly confirmed isolated copy and non-production APP_ENV are required.')
            ->assertExitCode(1);
    }

    public function test_clean_reference_checks_pass_without_writing_records(): void
    {
        DB::table('customers')->insert(['customer_id' => 'PROBE-A']);
        DB::table('packages')->insert(['package_id' => 'PROBE-PKG', 'customer_id' => 'PROBE-A']);
        $before = DB::table('packages')->orderBy('id')->get()->toJson();
        $customers = DB::table('customers')->orderBy('id')->get()->toJson();

        $this->artisan('hfl:customer-integrity', ['--isolated-copy' => true])
            ->expectsOutput('packages unmatched nonempty references: 0')
            ->expectsOutput('PASS: scoped reference checks only; not a deployment approval.')
            ->assertExitCode(0);

        $this->assertSame($before, DB::table('packages')->orderBy('id')->get()->toJson());
        $this->assertSame($customers, DB::table('customers')->orderBy('id')->get()->toJson());
    }

    public function test_orphan_reference_blocks_preflight_without_repair(): void
    {
        // Deliberately model legacy invalid rows only inside this rolled-back test.
        $this->deferForeignKeysForLegacyFixture();
        DB::table('invoices')->insert(['invoice_no' => 'PROBE-INV', 'customer_id' => 'MISSING-ID']);
        $before = DB::table('invoices')->get()->toJson();

        $this->artisan('hfl:customer-integrity', ['--isolated-copy' => true])
            ->expectsOutput('invoices unmatched nonempty references: 1')
            ->expectsOutput('NO-GO: customer references require reconciliation.')
            ->assertExitCode(1);

        $this->assertSame($before, DB::table('invoices')->get()->toJson());
    }

    public function test_case_alias_is_not_a_valid_reference(): void
    {
        // Deliberately model legacy invalid rows only inside this rolled-back test.
        $this->deferForeignKeysForLegacyFixture();
        DB::table('customers')->insert(['customer_id' => 'PROBE-A']);
        DB::table('packages')->insert(['package_id' => 'PROBE-CASE', 'customer_id' => 'probe-a']);

        $this->artisan('hfl:customer-integrity', ['--isolated-copy' => true])
            ->expectsOutput('packages unmatched nonempty references: 1')
            ->assertExitCode(1);
    }

    public function test_pending_historical_migration_blocks_preflight(): void
    {
        DB::table('migrations')->where('migration', '2026_09_22_110000_standardize_hfl_customer_ids')->delete();
        DB::table('customers')->insert(['customer_id' => 'LEGACY-ID']);

        $this->artisan('hfl:customer-integrity', ['--isolated-copy' => true])
            ->expectsOutput('NO-GO: historical customer-ID migration is not recorded. Do not run it on populated data without a reviewed upgrade plan.')
            ->assertExitCode(1);

        $this->assertDatabaseHas('customers', ['customer_id' => 'LEGACY-ID']);
    }

    public function test_temporary_customer_id_blocks_preflight(): void
    {
        DB::table('customers')->insert(['customer_id' => '__HFL_MIGRATING_1']);

        $this->artisan('hfl:customer-integrity', ['--isolated-copy' => true])
            ->expectsOutput('Customers with invalid or temporary IDs: 1')
            ->assertExitCode(1);
    }
}
