<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV212CLinkageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create([
            'name' => 'Synthetic linkage staff', 'email' => 'linkage@example.invalid',
            'password' => bcrypt('synthetic-only'), 'role' => 'Super Admin', 'is_active' => true,
        ]));
        DB::table('customers')->insert(['customer_id' => 'V212C-LINK', 'username' => 'v212c-link']);
    }

    private function payload(): array
    {
        return ['customer_id' => 'V212C-LINK', 'items' => [['description' => 'Synthetic service', 'amount' => '100.0000', 'quantity' => 1]], 'discount' => '0', 'tax' => '0'];
    }

    private function quote(): int
    {
        return (int) $this->postJson('/api/v1/quotations', $this->payload() + ['status' => 'Draft'])->assertSuccessful()->json('data.id');
    }

    public function test_number_uses_database_identity_after_legacy_gap(): void
    {
        DB::table('quotations')->insert(['id' => 100, 'quotation_no' => 'HFL-QTN-000002', 'customer_id' => 'V212C-LINK']);
        $id = $this->quote();
        $this->assertGreaterThan(100, $id);
        $this->assertDatabaseHas('quotations', ['id' => $id, 'quotation_no' => 'HFL-QTN-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        $this->assertDatabaseHas('quotations', ['id' => 100, 'quotation_no' => 'HFL-QTN-000002']);
        $this->assertDatabaseCount('quotations', 2);
    }

    public function test_legacy_number_collision_rolls_back_creation(): void
    {
        DB::table('quotations')->insert(['id' => 100, 'quotation_no' => 'HFL-QTN-000101', 'customer_id' => 'V212C-LINK']);
        $this->postJson('/api/v1/quotations', $this->payload() + ['status' => 'Draft'])->assertStatus(422);
        $this->assertDatabaseCount('quotations', 1);
        $this->assertDatabaseHas('quotations', ['id' => 100, 'quotation_no' => 'HFL-QTN-000101']);
    }

    public function test_manual_invoice_cannot_attach_existing_or_unknown_quote(): void
    {
        $id = $this->quote();
        foreach ([$id, $id + 10000] as $link) {
            $this->postJson('/api/v1/invoices', $this->payload() + ['quotation_id' => $link])->assertStatus(422);
        }
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'Draft']);
        $created = $this->postJson('/api/v1/quotations/'.$id.'/accept')->assertSuccessful()->json('data.invoice.id');
        $this->assertNotNull($created);
        $this->postJson('/api/v1/invoices', $this->payload() + ['quotation_id' => $id])->assertStatus(422);
        $this->postJson('/api/v1/quotations/'.$id.'/accept')->assertSuccessful()->assertJsonPath('data.invoice.id', $created);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_ordinary_manual_invoice_remains_unlinked(): void
    {
        foreach ([$this->payload(), $this->payload() + ['quotation_id' => null]] as $data) {
            $id = $this->postJson('/api/v1/invoices', $data)->assertSuccessful()->json('data.id');
            $this->assertNotNull($id);
            $this->assertDatabaseHas('invoices', ['id' => $id, 'quotation_id' => null]);
        }
        $this->assertDatabaseCount('invoices', 2);
    }
}
