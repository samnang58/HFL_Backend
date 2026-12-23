<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV24InvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('customers')->insert([['customer_id' => 'PROBE-A'], ['customer_id' => 'PROBE-B']]);
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic V24 Staff',
            'email' => 'v24-regression@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]));
    }

    private function package(string $suffix, string $customer = 'PROBE-A'): int
    {
        return DB::table('packages')->insertGetId([
            'package_id' => 'V24-PKG-'.$suffix,
            'tracking_number' => 'V24-TRACK-'.$suffix,
            'customer_id' => $customer,
            'status' => 'Invoiced',
        ]);
    }

    private function invoice(array $items, array $extra = []): int
    {
        return DB::table('invoices')->insertGetId(array_replace([
            'invoice_no' => 'V24-INV-PROBE',
            'customer_id' => 'PROBE-A',
            'items' => json_encode($items, JSON_THROW_ON_ERROR),
            'grand_total' => 100,
            'paid_amount' => 0,
            'outstanding' => 100,
            'status' => 'Unpaid',
            'is_test' => false,
        ], $extra));
    }

    private function shipping(int $package): array
    {
        return ['type' => 'shipping', 'package_id' => $package, 'amount' => 100];
    }

    private function edit(int $invoice)
    {
        return $this->patchJson('/api/v1/invoices/'.$invoice.'/billing', [
            'final_cbm' => 2,
            'final_weight' => 10,
            'pricing_type' => 'GC',
            'rate' => 50,
            'delivery_fee' => 5,
            'handling_fee' => 0,
            'warehouse_fee' => 0,
            'other_fee' => 0,
            'discount' => 2,
        ]);
    }

    private function assertRejectedUnchanged(int $invoice): void
    {
        $before = DB::table('invoices')->find($invoice);
        $packages = DB::table('packages')->orderBy('id')->get()->toArray();
        $this->edit($invoice)->assertUnprocessable();
        $this->assertEquals($before, DB::table('invoices')->find($invoice));
        $this->assertEquals($packages, DB::table('packages')->orderBy('id')->get()->toArray());
    }

    public function test_generic_update_cannot_change_financial_or_customer_fields(): void
    {
        $id = $this->invoice([['description' => 'Service', 'amount' => 100]]);
        $before = DB::table('invoices')->find($id);
        foreach ([
            ['customer_id' => 'PROBE-B'],
            ['items' => [['amount' => 1]]],
            ['discount' => 99],
            ['tax' => 99],
            ['status' => 'Paid'],
            ['grand_total' => 1],
            ['meta' => ['other_fee' => 100]],
            ['quotation_id' => 1],
        ] as $payload) {
            $this->patchJson('/api/v1/invoices/'.$id, $payload)->assertUnprocessable();
        }
        $this->assertEquals($before, DB::table('invoices')->find($id));
    }

    public function test_due_date_update_preserves_amounts(): void
    {
        $id = $this->invoice([['description' => 'Service', 'amount' => 100]]);
        $this->patchJson('/api/v1/invoices/'.$id, ['due_date' => '2027-01-15'])->assertSuccessful();
        $this->assertDatabaseHas('invoices', ['id' => $id, 'due_date' => '2027-01-15', 'grand_total' => 100, 'outstanding' => 100]);
    }

    public function test_void_invoice_cannot_be_updated(): void
    {
        $id = $this->invoice([], ['status' => 'Voided']);
        $this->patchJson('/api/v1/invoices/'.$id, ['due_date' => '2027-01-15'])->assertUnprocessable();
    }

    public function test_partially_paid_invoice_cannot_be_repriced(): void
    {
        $id = $this->invoice([$this->shipping($this->package('PAID'))], [
            'status' => 'Partially Paid', 'paid_amount' => 40, 'outstanding' => 60,
        ]);
        $this->assertRejectedUnchanged($id);
    }

    public function test_payment_history_blocks_repricing_even_when_paid_amount_is_stale(): void
    {
        $id = $this->invoice([$this->shipping($this->package('HISTORY'))]);
        DB::table('payments')->insert([
            'payment_no' => 'V24-PAY-HISTORY', 'receipt_no' => 'V24-RCP-HISTORY',
            'invoice_id' => (string) $id, 'customer_id' => 'PROBE-A', 'amount' => 20,
            'is_test' => false,
        ]);
        $this->assertRejectedUnchanged($id);
    }

    public function test_combined_invoice_cannot_lose_shipping_lines(): void
    {
        $id = $this->invoice([
            $this->shipping($this->package('ONE')),
            $this->shipping($this->package('TWO')),
        ]);
        $this->assertRejectedUnchanged($id);
    }

    public function test_foreign_package_cannot_be_edited_through_invoice(): void
    {
        $id = $this->invoice([$this->shipping($this->package('FOREIGN', 'PROBE-B'))]);
        $this->assertRejectedUnchanged($id);
    }

    public function test_unknown_fee_cannot_be_silently_discarded(): void
    {
        $pkg = $this->package('UNKNOWN');
        $id = $this->invoice([$this->shipping($pkg), [
            'type' => 'fee', 'package_id' => $pkg, 'description' => 'Custom charge', 'amount' => 10,
        ]]);
        $this->assertRejectedUnchanged($id);
    }

    public function test_valid_unpaid_single_package_billing_still_works(): void
    {
        $pkg = $this->package('VALID');
        $id = $this->invoice([$this->shipping($pkg)]);
        $this->edit($id)->assertSuccessful();
        $this->assertDatabaseHas('invoices', ['id' => $id, 'grand_total' => 103, 'outstanding' => 103, 'status' => 'Unpaid']);
        $this->assertDatabaseHas('packages', ['id' => $pkg, 'grand_total' => 103]);
        $this->assertCount(2, json_decode(DB::table('invoices')->where('id', $id)->value('items'), true));
    }
}
