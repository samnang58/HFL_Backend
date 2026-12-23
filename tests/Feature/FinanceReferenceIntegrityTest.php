<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FinanceReferenceIntegrityTest extends TestCase
{
    use RefreshDatabase, LegacyFixture;

    public function test_invoice_references_match_exactly(): void
    {
        foreach ([1234, 1235] as $invoiceId) {
            DB::table('invoices')->insert(['id' => $invoiceId, 'invoice_no' => 'REFERENCE-'.$invoiceId]);
        }
        // Deliberately model legacy invalid rows only inside this rolled-back test.
        $this->deferForeignKeysForLegacyFixture();
        foreach (['1234','0001234','1234x','1234 ','1235',null] as $id) {
            $payment = ['invoice_id' => $id, 'amount' => 10];
            if (in_array($id, ['0001234', '1234x', '1234 '], true)) {
                $this->insertLegacyPayment($payment);
            } else {
                DB::table('payments')->insert($payment);
            }
        }

        $q = Payment::forInvoiceIds([1234]);

        $this->assertSame(
            ['1234','1234'],
            $q->getQuery()->getBindings()
        );

        $this->assertSame(
            ['1234'],
            $q->pluck('invoice_id')->all()
        );

        $this->assertSame(
            ['1234','1235'],
            Payment::forInvoiceIds([1234,1235])
                ->orderBy('id')->pluck('invoice_id')->all()
        );

        $this->assertSame(
            0, Payment::forInvoiceIds([])->count()
        );

        $this->expectException(\InvalidArgumentException::class);
        Payment::forInvoiceIds(['0001234']);
    }

    public function test_finance_actor_foreign_keys(): void
    {
        $this->assertSame(
            'sqlite', DB::connection()->getDriverName()
        );
        $this->assertSame(
            ':memory:', DB::connection()->getDatabaseName()
        );

        $user = DB::table('users')->insertGetId([
            'name' => 'Synthetic finance actor',
            'email' => 'finance-actor@example.invalid',
            'password' => bcrypt('synthetic-only'),
        ]);

        $closing = DB::table('financial_closings')->insertGetId([
            'period_type' => 'daily',
            'period_start' => '2026-12-09',
            'period_end' => '2026-12-09',
            'closed_by' => $user,
            'closed_at' => '2026-12-09 12:00:00',
        ]);

        $audit = DB::table('financial_closing_audits')->insertGetId([
            'financial_closing_id' => $closing,
            'action' => 'close',
            'performed_by' => $user,
            'performed_at' => '2026-12-09 12:00:00',
            'new_status' => 'Closed',
        ]);

        foreach ([
            ['financial_closings',$closing,'closed_by'],
            ['financial_closings',$closing,'reopened_by'],
            ['financial_closing_audits',$audit,'performed_by'],
        ] as [$table,$id,$column]) {
            try {
                DB::table($table)->where('id',$id)
                    ->update([$column => 99999999]);

                $this->fail('Orphan actor was accepted.');
            } catch (QueryException $e) {
                $this->assertStringContainsString(
                    'FOREIGN KEY constraint failed',
                    $e->getMessage()
                );
            }
        }

        $this->expectException(QueryException::class);
        DB::table('users')->where('id',$user)->delete();
    }
}
