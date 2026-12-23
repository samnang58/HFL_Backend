<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV23PaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('customers')->insert([['customer_id' => 'V23-CUSTOMER'], ['customer_id' => 'OTHER-CUSTOMER']]);
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic V23 Staff',
            'email' => 'v23-regression@example.invalid',
            'password' => bcrypt('synthetic-only'),
            'role' => 'Super Admin',
            'is_active' => true,
        ]));
    }

    private function invoice(string $number, string $status = 'Unpaid'): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_no' => 'V23-INV-'.$number,
            'customer_id' => 'V23-CUSTOMER',
            'items' => json_encode([['description' => 'Synthetic service', 'amount' => 100]]),
            'subtotal' => 100,
            'grand_total' => 100,
            'paid_amount' => 0,
            'outstanding' => 100,
            'status' => $status,
            'is_test' => false,
        ]);
    }

    private function payload(int $invoice, array $overrides = []): array
    {
        return array_replace([
            'invoice_id' => $invoice,
            'customer_id' => 'V23-CUSTOMER',
            'amount' => 100,
            'method' => 'Cash',
            'reference' => 'SYNTHETIC-REF',
            'idempotency_key' => 'v23-synthetic-key',
        ], $overrides);
    }

    public function test_exact_retry_after_full_payment_returns_same_payment(): void
    {
        $id = $this->invoice('REPLAY');
        $payload = $this->payload($id);
        $payment = $this->postJson('/api/v1/payments', $payload)
            ->assertSuccessful()->json('data.payment.id');
        $this->assertNotNull($payment);
        $this->postJson('/api/v1/payments', $payload)
            ->assertSuccessful()->assertJsonPath('data.id', $payment);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('incomes', 1);
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'Paid', 'paid_amount' => 100, 'outstanding' => 0]);
    }

    public function test_same_key_on_another_invoice_is_rejected_without_writes(): void
    {
        $one = $this->invoice('ONE');
        $two = $this->invoice('TWO');
        $this->postJson('/api/v1/payments', $this->payload($one))->assertSuccessful();
        $this->postJson('/api/v1/payments', $this->payload($two))->assertStatus(409);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('incomes', 1);
        $this->assertDatabaseHas('invoices', ['id' => $two, 'status' => 'Unpaid', 'paid_amount' => 0, 'outstanding' => 100]);
    }

    public function test_same_key_with_changed_fields_is_rejected(): void
    {
        $id = $this->invoice('CONFLICT');
        $payload = $this->payload($id, ['amount' => 40, 'paid_at' => '2026-01-01 10:00:00']);
        $this->postJson('/api/v1/payments', $payload)->assertSuccessful();
        foreach ([
            ['amount' => 41],
            ['customer_id' => 'OTHER-CUSTOMER'],
            ['method' => 'Bank'],
            ['reference' => 'OTHER-REF'],
            ['paid_at' => '2026-01-02 10:00:00'],
        ] as $changes) {
            $this->postJson('/api/v1/payments', array_replace($payload, $changes))->assertStatus(409);
        }
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('incomes', 1);
        $this->assertDatabaseHas('invoices', ['id' => $id, 'paid_amount' => 40, 'outstanding' => 60]);
    }

    public function test_key_reserved_by_test_payment_fails_closed(): void
    {
        $id = $this->invoice('TEST-KEY');
        DB::table('payments')->insert([
            'payment_no' => 'V23-TEST-PAY',
            'receipt_no' => 'V23-TEST-RCP',
            'invoice_id' => (string) $id,
            'customer_id' => 'V23-CUSTOMER',
            'amount' => 100,
            'method' => 'Cash',
            'reference' => 'SYNTHETIC-REF',
            'idempotency_key' => 'v23-synthetic-key',
            'is_test' => true,
        ]);
        $this->postJson('/api/v1/payments', $this->payload($id))->assertStatus(409);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('incomes', 0);
        $this->assertDatabaseHas('invoices', ['id' => $id, 'paid_amount' => 0, 'outstanding' => 100]);
    }

    public function test_voided_invoice_rejects_new_payment(): void
    {
        $id = $this->invoice('VOIDED', 'Voided');
        $this->postJson('/api/v1/payments', $this->payload($id))->assertStatus(422);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('incomes', 0);
    }

    public function test_distinct_keys_allow_legitimate_partial_payments(): void
    {
        $id = $this->invoice('PARTIAL');
        $this->postJson('/api/v1/payments', $this->payload($id, ['amount' => 40]))->assertSuccessful();
        $this->postJson('/api/v1/payments', $this->payload($id, [
            'amount' => 60, 'idempotency_key' => 'v23-second-key',
        ]))->assertSuccessful();
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('incomes', 2);
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'Paid', 'paid_amount' => 100, 'outstanding' => 0]);
    }
}
