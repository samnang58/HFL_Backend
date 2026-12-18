<?php

namespace Tests\Feature;

use App\Jobs\ChinaCustomerSyncJob;
use App\Models\Customer;
use App\Services\ChinaCustomerSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class ChinaCustomerSyncTest extends TestCase
{
    use RefreshDatabase;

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
    }

    private function customer(array $attributes = []): Customer
    {
        return new Customer(array_merge([
            'customer_id' => 'HFL9999',
            'customer_code' => 'HFL9999',
            'full_name' => 'Synthetic Customer',
            'status' => 'Active',
            'phone' => '000000000',
            'email' => 'synthetic@example.com',
            'password' => 'synthetic-password',
        ], $attributes));
    }

    public function test_sync_is_disabled(): void
    {
        $this->assertFalse(
            app(ChinaCustomerSyncService::class)->enabled()
        );
    }

    public function test_payload_contains_only_allowed_fields(): void
    {
        $payload = app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer());

        $this->assertSame([
            'customer_id' => 'HFL9999',
            'customer_name' => 'Synthetic Customer',
            'customer_code' => 'HFL9999',
            'status' => 'active',
        ], $payload);

        Http::assertNothingSent();
    }

    public function test_inactive_status_is_supported(): void
    {
        $payload = app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'status' => 'Inactive',
            ]));

        $this->assertSame('inactive', $payload['status']);
    }

    public function test_mismatched_customer_code_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'customer_code' => 'HFL9998',
            ]));
    }

    public function test_missing_customer_code_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'customer_code' => null,
            ]));
    }

    public function test_unregistered_prefix_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'customer_id' => 'ZZZZ9999',
                'customer_code' => 'ZZZZ9999',
            ]));
    }

    public function test_test_customer_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'customer_id' => 'HFLTEST9999',
                'customer_code' => 'HFLTEST9999',
            ]));
    }

    public function test_invalid_status_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'status' => 'Unknown',
            ]));
    }

    public function test_empty_customer_name_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ChinaCustomerSyncService::class)
            ->buildPayload($this->customer([
                'full_name' => '',
            ]));
    }

    public function test_disabled_job_sends_nothing(): void
    {
        (new ChinaCustomerSyncJob(1))
            ->handle(app(ChinaCustomerSyncService::class));

        Http::assertNothingSent();
    }

    public function test_enabled_job_fails_closed_without_transport(): void
    {
        config(['china_customer_sync.enabled' => true]);

        $customer = $this->customer();
        $customer->save();

        try {
            (new ChinaCustomerSyncJob((int) $customer->id))
                ->handle(app(ChinaCustomerSyncService::class));

            $this->fail('Unconfigured transport must fail closed.');
        } catch (LogicException $e) {
            $this->assertSame(
                'YangCheng customer API is not configured.',
                $e->getMessage()
            );
        }

        Http::assertNothingSent();
    }
}
