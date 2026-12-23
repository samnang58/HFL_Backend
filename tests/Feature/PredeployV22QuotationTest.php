<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV22QuotationTest extends TestCase
{
    use RefreshDatabase, LegacyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic V22 Staff',
            'email' => 'v22-regression@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]));
        DB::table('customers')->insert(['customer_id' => 'V22-CUSTOMER', 'username' => 'v22-customer']);
    }

    private function quotation(string $status = 'Draft', string $customer = 'V22-CUSTOMER'): int
    {
        return DB::table('quotations')->insertGetId([
            'quotation_no' => 'V22-QTN',
            'customer_id' => $customer,
            'status' => $status,
            'items' => json_encode([['description' => 'Synthetic service', 'amount' => 100]]),
            'subtotal' => 100,
            'discount' => 5,
            'tax' => 0,
            'grand_total' => 95,
            'is_test' => false,
        ]);
    }

    private function linked(int $id, string $number, string $status = 'Unpaid'): int
    {
        return DB::table('invoices')->insertGetId([
            'quotation_id' => (string) $id,
            'invoice_no' => $number,
            'customer_id' => 'V22-CUSTOMER',
            'status' => $status,
            'is_test' => false,
        ]);
    }

    public function test_repeat_acceptance_returns_same_invoice(): void
    {
        $id = $this->quotation();
        $url = '/api/v1/quotations/'.$id.'/accept';
        $first = $this->postJson($url)->assertSuccessful();
        $invoiceId = $first->json('data.invoice.id');
        $this->postJson($url)->assertSuccessful()->assertJsonPath('data.invoice.id', $invoiceId);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Accepted']);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'quotation_id' => (string) $id, 'grand_total' => 95, 'outstanding' => 95]);
        $this->assertMatchesRegularExpression('/^HFL-INV-[0-9]{8}-[0-9]{6,}$/', $first->json('data.invoice.invoice_no'));
    }

    public function test_accepted_quotation_without_invoice_requires_reconciliation(): void
    {
        $id = $this->quotation('Accepted');
        $this->postJson('/api/v1/quotations/'.$id.'/accept')->assertStatus(409);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_multiple_linked_invoices_require_reconciliation(): void
    {
        $id = $this->quotation('Accepted');
        $this->linked($id, 'V22-OLD-1');
        $this->linked($id, 'V22-OLD-2');
        $this->postJson('/api/v1/quotations/'.$id.'/accept')->assertStatus(409);
        $this->assertDatabaseCount('invoices', 2);
    }

    public function test_voided_invoice_is_not_returned_as_active(): void
    {
        $id = $this->quotation('Accepted');
        $this->linked($id, 'V22-VOID', 'Voided');
        $this->postJson('/api/v1/quotations/'.$id.'/accept')->assertStatus(409);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_invalid_customer_does_not_change_quotation(): void
    {
        // Deliberately model legacy invalid rows only inside this rolled-back test.
        $this->deferForeignKeysForLegacyFixture();
        $id = $this->quotation('Draft', 'V22-MISSING');
        $this->postJson('/api/v1/quotations/'.$id.'/accept')->assertUnprocessable();
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Draft']);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_invoice_finalization_failure_rolls_back_insert(): void
    {
        $id = $this->quotation();
        Invoice::updating(function () {
            throw new \RuntimeException('Synthetic invoice finalization failure');
        });
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/v1/quotations/'.$id.'/accept');
            $this->fail('Expected synthetic failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic invoice finalization failure', $e->getMessage());
        }
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Draft']);
    }
}
