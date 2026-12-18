<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PaymentDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV212CQuotationIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/quotations';

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic quotation staff', 'email' => 'quote-integrity@example.invalid',
            'password' => bcrypt('synthetic-only'), 'role' => 'Super Admin', 'is_active' => true,
        ]));
        DB::table('customers')->insert(['customer_id' => 'V212C-CUSTOMER', 'username' => 'v212c-customer']);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'customer_id' => 'V212C-CUSTOMER', 'status' => 'Draft',
            'items' => [['description' => 'Synthetic service', 'amount' => '100.0000', 'quantity' => 1]],
            'discount' => '5.0000', 'tax' => '0.0000',
        ], $overrides);
    }

    private function createQuote(array $overrides = []): int
    {
        return (int) $this->postJson(self::URL, $this->payload($overrides))->assertSuccessful()->json('data.id');
    }

    private function totals(int $id, string $subtotal, string $discount, string $tax, string $grand): void
    {
        $row = DB::table('quotations')->find($id);
        foreach (['subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax, 'grand_total' => $grand] as $field => $value) {
            $this->assertSame(PaymentDecimal::units($value), PaymentDecimal::units($row->$field), $field);
        }
    }

    public function test_partial_update_recalculates_and_preserves_item_metadata(): void
    {
        $id = $this->createQuote();
        $items = [['description' => 'Updated synthetic service', 'quantity' => 2, 'amount' => '150.0000']];
        $this->patchJson(self::URL.'/'.$id, ['items' => $items])->assertSuccessful();
        $this->totals($id, '150', '5', '0', '145');
        $this->assertSame($items, json_decode(DB::table('quotations')->find($id)->items, true));
        $this->patchJson(self::URL.'/'.$id, ['tax' => '0.0001', 'discount' => '10'])->assertSuccessful();
        $this->totals($id, '150', '10', '0.0001', '140.0001');
    }

    public function test_exact_totals_and_discount_clamp(): void
    {
        $id = $this->createQuote(['items' => [['amount' => '0.3000'], ['amount' => '0.6000']], 'discount' => '0', 'tax' => '0']);
        $this->totals($id, '0.9', '0', '0', '0.9');
        $this->patchJson(self::URL.'/'.$id, ['discount' => '1', 'tax' => '0.0001'])->assertSuccessful();
        $this->totals($id, '0.9', '0.9', '0.0001', '0.0001');
    }

    public function test_invalid_items_and_overflow_rejected_without_write(): void
    {
        $id = $this->createQuote();
        foreach ([[['amount' => '-1']], [['amount' => '0.12345']], [['description' => 'missing amount']], ['invalid'], [['amount' => '99999999999.9999'], ['amount' => '0.0001']]] as $items) {
            $this->patchJson(self::URL.'/'.$id, ['items' => $items])->assertStatus(422);
        }
        $this->patchJson(self::URL.'/'.$id, ['tax' => '99999999999.9999'])->assertStatus(422);
        $this->totals($id, '100', '5', '0', '95');
        $this->assertDatabaseCount('quotations', 1);
    }

    public function test_cannot_spoof_accepted_status(): void
    {
        $this->postJson(self::URL, $this->payload(['status' => 'Accepted']))->assertStatus(422);
        $id = $this->createQuote();
        $this->patchJson(self::URL.'/'.$id, ['status' => ' accepted '])->assertStatus(422);
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Draft']);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_accepted_quote_cannot_be_edited_or_deleted_and_replay_remains_safe(): void
    {
        $id = $this->createQuote();
        $invoice = $this->postJson(self::URL.'/'.$id.'/accept')->assertSuccessful()->json('data.invoice.id');
        $this->assertNotNull($invoice);
        $this->patchJson(self::URL.'/'.$id, ['discount' => '20'])->assertStatus(409);
        $this->deleteJson(self::URL.'/'.$id)->assertStatus(405);
        $this->assertDatabaseHas('quotations', ['id' => $id]);
        $this->postJson(self::URL.'/'.$id.'/accept')->assertSuccessful()->assertJsonPath('data.invoice.id', $invoice);
        $this->totals($id, '100', '5', '0', '95');
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_legacy_linked_draft_cannot_be_edited_or_deleted(): void
    {
        $id = $this->createQuote();
        DB::table('invoices')->insert(['invoice_no' => 'SYNTHETIC-LEGACY-LINK', 'quotation_id' => (string) $id, 'customer_id' => 'V212C-CUSTOMER', 'status' => 'Unpaid']);
        $this->patchJson(self::URL.'/'.$id, ['customer_name' => 'Changed'])->assertStatus(409);
        $this->deleteJson(self::URL.'/'.$id)->assertStatus(405);
        $this->assertDatabaseHas('quotations', ['id' => $id]);
        $this->postJson(self::URL.'/'.$id.'/accept')->assertStatus(409);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_stale_stored_totals_block_acceptance_without_repair(): void
    {
        $id = $this->createQuote();
        DB::table('quotations')->where('id', $id)->update(['grand_total' => '94']);
        $this->patchJson(self::URL.'/'.$id, ['customer_name' => 'Synthetic metadata'])->assertSuccessful();
        $this->postJson(self::URL.'/'.$id.'/accept')->assertStatus(409);
        $this->totals($id, '100', '5', '0', '94');
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Draft']);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_unlinked_draft_delete_route_remains_disabled(): void
    {
        $id = $this->createQuote();
        $this->deleteJson(self::URL.'/'.$id)->assertStatus(405);
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Draft']);
        $this->assertDatabaseCount('invoices', 0);
    }
}
