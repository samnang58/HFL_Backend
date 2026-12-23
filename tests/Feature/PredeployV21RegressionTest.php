<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Synthetic API regression probes for the V2.1 patch. */
final class PredeployV21RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('customers')->insert([['customer_id' => 'PROBE-A'], ['customer_id' => 'PROBE-B']]);
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic V21 Staff',
            'email' => 'v21-regression@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]));
    }

    private function package(string $customer, string $suffix): int
    {
        return DB::table('packages')->insertGetId([
            'package_id' => 'V21-PKG-'.$suffix,
            'tracking_number' => 'V21-TRACK-'.$suffix,
            'customer_id' => $customer,
            'status' => 'Invoiced',
        ]);
    }

    private function invoice(array $items): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_no' => 'V21-INV-PROBE',
            'customer_id' => 'PROBE-A',
            'items' => json_encode($items, JSON_THROW_ON_ERROR),
            'subtotal' => 100,
            'grand_total' => 100,
            'paid_amount' => 0,
            'outstanding' => 100,
            'status' => 'Unpaid',
            'is_test' => false,
        ]);
    }

    private function pay(int $invoice, int $amount = 100)
    {
        return $this->postJson('/api/v1/payments', [
            'invoice_id' => $invoice,
            'customer_id' => 'PROBE-A',
            'amount' => $amount,
            'method' => 'Cash',
            'idempotency_key' => 'v21-payment-'.$invoice.'-'.$amount,
        ]);
    }

    private function assertUnposted(int $invoice): void
    {
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('incomes', 0);
        $this->assertDatabaseCount('tracking_events', 0);
        $row = DB::table('invoices')->where('id', $invoice)->first();
        $this->assertSame('Unpaid', $row->status);
        $this->assertEqualsWithDelta(0, (float) $row->paid_amount, 0.00001);
        $this->assertEqualsWithDelta(100, (float) $row->outstanding, 0.00001);
    }

    public function test_fee_lines_are_counted_exactly_once(): void
    {
        $response = $this->postJson('/api/v1/invoices', [
            'customer_id' => 'PROBE-A',
            'items' => [
                ['type' => 'product', 'description' => 'Goods', 'amount' => 100],
                ['type' => 'shipping', 'description' => 'Other fee', 'amount' => 20],
                ['type' => 'other_fee', 'description' => 'Handling', 'amount' => 5],
                ['type' => 'service', 'description' => 'Other fee', 'amount' => 3],
            ],
            'discount' => 2,
        ])->assertSuccessful();

        $data = $response->json('data');
        foreach (['subtotal' => 100, 'grand_total' => 126, 'outstanding' => 126] as $key => $amount) {
            $this->assertEqualsWithDelta($amount, (float) $data[$key], 0.00001);
        }
        $this->assertEqualsWithDelta(20, (float) $data['meta']['shipping_fee'], 0.00001);
        $this->assertEqualsWithDelta(8, (float) $data['meta']['other_fee'], 0.00001);
    }

    public function test_cross_customer_package_rejects_entire_payment(): void
    {
        $own = $this->package('PROBE-A', 'OWN');
        $foreign = $this->package('PROBE-B', 'FOREIGN');
        $invoice = $this->invoice([['package_id' => $own], ['package_id' => $foreign]]);
        $this->pay($invoice)->assertUnprocessable();
        $this->assertUnposted($invoice);
        foreach ([$own, $foreign] as $id) {
            $this->assertDatabaseHas('packages', ['id' => $id, 'status' => 'Invoiced']);
        }
    }

    public function test_missing_package_rejects_entire_payment(): void
    {
        $invoice = $this->invoice([['package_id' => 999999999]]);
        $this->pay($invoice)->assertUnprocessable();
        $this->assertUnposted($invoice);
    }

    public function test_noncanonical_package_reference_rejects_entire_payment(): void
    {
        $package = $this->package('PROBE-A', 'ALIAS');
        $invoice = $this->invoice([['package_id' => '000'.$package]]);
        $this->pay($invoice)->assertUnprocessable();
        $this->assertUnposted($invoice);
        $this->assertDatabaseHas('packages', ['id' => $package, 'status' => 'Invoiced']);
    }

    public function test_valid_payment_updates_each_unique_package_once(): void
    {
        $one = $this->package('PROBE-A', 'ONE');
        $two = $this->package('PROBE-A', 'TWO');
        $invoice = $this->invoice([
            ['package_id' => $one],
            ['package_id' => (string) $one],
            ['package_id' => $two],
            ['description' => 'Non-package service'],
        ]);
        $this->pay($invoice, 40)->assertSuccessful();
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'Partially Paid', 'outstanding' => 60]);
        foreach ([$one, $two] as $id) {
            $this->assertDatabaseHas('packages', ['id' => $id, 'status' => 'Partially Paid']);
        }
        $this->assertDatabaseCount('tracking_events', 2);
        $this->pay($invoice, 60)->assertSuccessful();
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'Paid', 'outstanding' => 0]);
        foreach ([$one, $two] as $id) {
            $this->assertDatabaseHas('packages', ['id' => $id, 'status' => 'Ready for Delivery']);
        }
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('incomes', 2);
        $this->assertDatabaseCount('tracking_events', 4);
    }

    public function test_existing_invoice_is_found_beyond_first_chunk(): void
    {
        $package = $this->package('PROBE-A', 'CHUNK');
        for ($i = 1; $i <= 250; $i++) {
            DB::table('invoices')->insert([
                'invoice_no' => 'V21-CHUNK-'.$i,
                'customer_id' => 'PROBE-A',
                'items' => '[]',
                'status' => 'Unpaid',
                'is_test' => false,
            ]);
        }
        $invoice = $this->invoice([['package_id' => $package]]);
        $this->postJson('/api/v1/invoices/from-package/'.$package, [])
            ->assertSuccessful()->assertJsonPath('data.id', $invoice);
        $this->assertDatabaseCount('invoices', 251);
    }
}
