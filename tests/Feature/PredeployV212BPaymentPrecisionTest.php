<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PaymentDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV212BPaymentPrecisionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $total = '1.0000', ?string $outstanding = null): array
    {
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic precision staff', 'email' => 'precision@example.invalid',
            'password' => bcrypt('synthetic-only'), 'role' => 'Super Admin', 'is_active' => true,
        ]));
        DB::table('customers')->insert([['customer_id' => 'V212B-CUSTOMER']]);
        $package = DB::table('packages')->insertGetId([
            'package_id' => 'V212B-PKG', 'tracking_number' => 'V212B-TRACK',
            'customer_id' => 'V212B-CUSTOMER', 'status' => 'Invoiced',
        ]);
        $invoice = DB::table('invoices')->insertGetId([
            'invoice_no' => 'V212B-INV', 'customer_id' => 'V212B-CUSTOMER',
            'items' => json_encode([['package_id' => $package, 'amount' => $total]]),
            'subtotal' => $total, 'grand_total' => $total, 'paid_amount' => '0.0000',
            'outstanding' => $outstanding ?? $total, 'status' => 'Unpaid', 'is_test' => false,
        ]);
        return [$invoice, $package];
    }

    private function pay(int $invoice, mixed $amount, string $key = 'v212b-first')
    {
        return $this->postJson('/api/v1/payments', [
            'invoice_id' => $invoice, 'customer_id' => 'V212B-CUSTOMER', 'amount' => $amount,
            'method' => 'Cash', 'reference' => 'SYNTHETIC', 'idempotency_key' => $key,
        ]);
    }

    private function state(array $fixture, string $paid, string $out, string $invoiceStatus, string $packageStatus, int $count): void
    {
        [$invoice, $package] = $fixture;
        $row = DB::table('invoices')->find($invoice);
        $this->assertSame(PaymentDecimal::units($paid), PaymentDecimal::units($row->paid_amount));
        $this->assertSame(PaymentDecimal::units($out), PaymentDecimal::units($row->outstanding));
        $this->assertSame($invoiceStatus, $row->status);
        $this->assertSame($packageStatus, DB::table('packages')->find($package)->status);
        $this->assertDatabaseCount('payments', $count);
        $this->assertDatabaseCount('incomes', $count);
        foreach (['payments', 'incomes'] as $table) {
            $sum = 0;
            foreach (DB::table($table)->pluck('amount') as $amount) {
                $units = PaymentDecimal::units($amount);
                $this->assertNotNull($units);
                $sum += $units;
            }
            $this->assertSame(PaymentDecimal::units($paid), $sum);
        }
    }

    public function test_rejects_one_unit_overpayment(): void
    {
        $f = $this->fixture();
        $this->pay($f[0], 1.0001)->assertStatus(422);
        $this->state($f, '0', '1', 'Unpaid', 'Invoiced', 0);
    }

    public function test_positive_remaining_unit_blocks_delivery_until_settled(): void
    {
        $f = $this->fixture();
        $this->pay($f[0], 0.9999)->assertSuccessful();
        $this->state($f, '0.9999', '0.0001', 'Partially Paid', 'Partially Paid', 1);
        $this->pay($f[0], '0.0001', 'v212b-final')->assertSuccessful();
        $this->state($f, '1', '0', 'Paid', 'Ready for Delivery', 2);
    }

    public function test_rejects_unrepresentable_and_subscale_amounts_without_writes(): void
    {
        $f = $this->fixture();
        foreach (['0.00001', 0.12345, '0.12345', '100000000000', '1e-4'] as $amount) {
            $this->pay($f[0], $amount)->assertStatus(422);
        }
        $this->state($f, '0', '1', 'Unpaid', 'Invoiced', 0);
    }

    public function test_exact_decimal_settlement_and_equivalent_replay(): void
    {
        $f = $this->fixture('0.9000');
        $this->pay($f[0], 0.3)->assertSuccessful();
        $payment = $this->pay($f[0], 0.6, 'v212b-final')->assertSuccessful()->json('data.payment.id');
        $this->assertNotNull($payment);
        $this->pay($f[0], '0.60000', 'v212b-final')->assertSuccessful()->assertJsonPath('data.id', $payment);
        $this->pay($f[0], '0.6001', 'v212b-final')->assertStatus(409);
        $this->state($f, '0.9', '0', 'Paid', 'Ready for Delivery', 2);
    }

    public function test_inconsistent_stored_invoice_fails_closed(): void
    {
        $f = $this->fixture('1.0000', '0.9999');
        $this->pay($f[0], '0.1')->assertStatus(422);
        $this->state($f, '0', '0.9999', 'Unpaid', 'Invoiced', 0);
    }

    public function test_integer_scale_range_and_format(): void
    {
        $this->assertSame(999999999999999, PaymentDecimal::units('99999999999.9999'));
        $this->assertSame('99999999999.9999', PaymentDecimal::format(999999999999999));
        $this->assertSame(1, PaymentDecimal::units(0.0001));
        $this->assertSame(0, PaymentDecimal::units('0.0000'));
        $this->assertSame('0.0001', PaymentDecimal::format(1));
        foreach ([null, true, [], -1, INF, NAN, '0.00001', '100000000000', '1e-4'] as $bad) {
            $this->assertNull(PaymentDecimal::units($bad));
        }
    }
}
