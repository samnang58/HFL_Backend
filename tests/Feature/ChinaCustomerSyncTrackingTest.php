<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ChinaCustomerSyncTrackingTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['china_customer_sync.enabled' => false]);

        Http::fake();
        Http::preventStrayRequests();

        DB::table('customer_id_prefixes')->insertOrIgnore([
            'prefix' => 'HFL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::create([
            'name' => 'Synthetic Staff',
            'email' => 'sync-test@example.com',
            'password' => bcrypt('synthetic-password'),
            'role' => 'super_admin',
            'permissions' => ['customers.view', 'customers.manage'],
            'is_active' => true,
        ]);

        $this->token = $user->createToken('sync-test')
            ->plainTextToken;
    }

    private function createCustomer(): Customer
    {
        $this->withToken($this->token)
            ->postJson('/api/v1/customers', [
                'customer_id' => 'HFL9999',
                'full_name' => 'Synthetic Customer',
                'password' => 'synthetic-password',
                'status' => 'Active',
            ])->assertSuccessful();

        return Customer::where('customer_id', 'HFL9999')
            ->firstOrFail();
    }

    private function updateCustomer(
        Customer $customer,
        array $changes
    ): void {
        $this->withToken($this->token)
            ->putJson(
                '/api/v1/customers/'.$customer->id,
                array_merge([
                    'full_name' => $customer->full_name,
                    'status' => $customer->status,
                ], $changes)
            )->assertSuccessful();
    }

    private function markSynced(): void
    {
        DB::table('customer_sync_logs')
            ->where('customer_id', 'HFL9999')
            ->update([
                'status' => 'synced',
                'attempts' => 1,
                'synced_at' => now(),
            ]);
    }

    public function test_create_customer_records_pending(): void
    {
        $this->createCustomer();

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'pending',
            'attempts' => 0,
        ]);

        Http::assertNothingSent();
    }

    public function test_name_update_records_pending(): void
    {
        $customer = $this->createCustomer();
        $this->markSynced();

        $this->updateCustomer($customer, [
            'full_name' => 'Updated Synthetic Customer',
        ]);

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'pending',
            'attempts' => 0,
            'synced_at' => null,
        ]);

        Http::assertNothingSent();
    }

    public function test_deactivation_records_pending(): void
    {
        $customer = $this->createCustomer();
        $this->markSynced();

        $this->updateCustomer($customer, [
            'status' => 'Inactive',
        ]);

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'pending',
        ]);
    }

    public function test_reactivation_records_pending(): void
    {
        $customer = $this->createCustomer();

        $this->updateCustomer($customer, [
            'status' => 'Inactive',
        ]);

        $this->markSynced();

        $this->updateCustomer($customer->fresh(), [
            'status' => 'Active',
        ]);

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'pending',
        ]);
    }

    public function test_phone_update_does_not_reset_sync(): void
    {
        $customer = $this->createCustomer();
        $this->markSynced();

        $this->updateCustomer($customer, [
            'phone' => '000000000',
        ]);

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'synced',
            'attempts' => 1,
        ]);
    }

    public function test_repeated_updates_do_not_duplicate_log(): void
    {
        $customer = $this->createCustomer();

        foreach (['Name A', 'Name B', 'Name C'] as $name) {
            $this->updateCustomer($customer->fresh(), [
                'full_name' => $name,
            ]);
        }

        $this->assertSame(
            1,
            DB::table('customer_sync_logs')
                ->where('customer_id', 'HFL9999')
                ->count()
        );

        Http::assertNothingSent();
    }

    public function test_password_update_does_not_reset_sync(): void
    {
        $customer = $this->createCustomer();
        $this->markSynced();

        $this->updateCustomer($customer, [
            'password' => 'new-synthetic-password',
        ]);

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'synced',
            'attempts' => 1,
        ]);

        Http::assertNothingSent();
    }

    public function test_pending_customer_cannot_be_deleted(): void
    {
        $customer = $this->createCustomer();

        $this->withToken($this->token)
            ->deleteJson('/api/v1/customers/'.$customer->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
        ]);

        $this->assertDatabaseHas('customer_sync_logs', [
            'customer_id' => 'HFL9999',
            'status' => 'pending',
        ]);

        Http::assertNothingSent();
    }

    public function test_synced_customer_cannot_be_deleted(): void
    {
        $customer = $this->createCustomer();
        $this->markSynced();

        $this->withToken($this->token)
            ->deleteJson('/api/v1/customers/'.$customer->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
        ]);
    }

    public function test_unlinked_customer_can_be_deleted(): void
    {
        $customer = Customer::create([
            'customer_id' => 'HFL9998',
            'customer_code' => 'HFL9998',
            'full_name' => 'Synthetic Unlinked Customer',
            'status' => 'Inactive',
        ]);

        $this->withToken($this->token)
            ->deleteJson('/api/v1/customers/'.$customer->id)
            ->assertSuccessful();

        $this->assertDatabaseMissing('customers', [
            'id' => $customer->id,
        ]);

        Http::assertNothingSent();
    }

    public function test_anonymous_delete_is_rejected(): void
    {
        $customer = Customer::create([
            'customer_id' => 'HFL9997',
            'customer_code' => 'HFL9997',
            'full_name' => 'Synthetic Protected Customer',
            'status' => 'Active',
        ]);

        $this->deleteJson('/api/v1/customers/'.$customer->id)
            ->assertUnauthorized();

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
        ]);
    }

}
