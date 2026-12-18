<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PredeployV212CPackageBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create([
            'name'=>'Synthetic billing staff', 'email'=>'v212c8@example.invalid',
            'password'=>bcrypt('synthetic-only'), 'role'=>'Super Admin', 'is_active'=>true,
        ]));
        DB::table('customers')->insert(['customer_id'=>'V212C8-A','username'=>'v212c8-a']);
        DB::table('customers')->insert(['customer_id'=>'V212C8-B','username'=>'v212c8-b']);
    }

    private function package(string $name, array $overrides=[]): int
    {
        return DB::table('packages')->insertGetId(array_replace([
            'package_id'=>'V212C8-P-'.$name, 'tracking_number'=>'V212C8-T-'.$name,
            'customer_id'=>'V212C8-A', 'status'=>'Invoiced',
        ], $overrides));
    }

    private function invoice(int $package, string $name, string $customer='V212C8-A'): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_no'=>'V212C8-I-'.$name, 'customer_id'=>$customer, 'status'=>'Unpaid',
            'items'=>json_encode([['package_id'=>$package,'amount'=>100]], JSON_THROW_ON_ERROR),
            'subtotal'=>100,'grand_total'=>100,'paid_amount'=>0,'outstanding'=>100,'is_test'=>false,
        ]);
    }

    private function bill($reference)
    {
        return $this->postJson('/api/v1/invoices/from-package/'.$reference, []);
    }

    public function test_cross_column_alias_collision_is_rejected(): void
    {
        $this->package('A', ['package_id'=>'V212C8-SHARED']);
        $this->package('B', ['tracking_number'=>'V212C8-SHARED']);
        $this->bill('V212C8-SHARED')->assertStatus(409);
        $this->assertDatabaseCount('invoices',0);
        $this->assertDatabaseCount('tracking_events',0);
    }

    public function test_numeric_primary_key_collision_with_alias_is_rejected(): void
    {
        $id=$this->package('A');
        $this->package('B',['tracking_number'=>(string)$id]);
        $this->bill($id)->assertStatus(409);
        $this->assertDatabaseCount('invoices',0);
    }

    public function test_combined_aliases_of_same_package_are_rejected_before_writes(): void
    {
        $id=$this->package('A');
        $this->postJson('/api/v1/invoices/from-packages',['package_ids'=>[$id,'V212C8-T-A']])->assertStatus(422);
        $this->assertDatabaseCount('invoices',0);
        $this->assertDatabaseCount('tracking_events',0);
    }

    public function test_unique_alias_replays_existing_invoice(): void
    {
        $id=$this->package('A');
        $invoice=$this->invoice($id,'A');
        $this->bill('V212C8-T-A')->assertSuccessful()->assertJsonPath('data.id',$invoice);
        $this->bill($id)->assertSuccessful()->assertJsonPath('data.id',$invoice);
        $this->assertDatabaseCount('invoices',1);
    }

    public function test_wrong_customer_existing_invoice_is_not_returned(): void
    {
        $id=$this->package('A');
        $this->invoice($id,'A','V212C8-B');
        $this->bill($id)->assertStatus(409);
        $this->assertDatabaseCount('invoices',1);
        $this->assertDatabaseCount('tracking_events',0);
    }

    public function test_multiple_active_invoice_links_require_reconciliation(): void
    {
        $id=$this->package('A');
        $this->invoice($id,'A');
        $this->invoice($id,'B');
        $this->bill($id)->assertStatus(409);
        $this->assertDatabaseCount('invoices',2);
        $this->assertDatabaseCount('tracking_events',0);
    }
}
