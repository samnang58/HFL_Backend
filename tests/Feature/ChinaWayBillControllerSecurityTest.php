<?php

namespace Tests\Feature;

use App\Models\PackageSyncLog;
use App\Models\User;
use App\Services\ChinaWayBillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillControllerSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PREVIEW = '/api/v1/china-sync/preview';
    private const SYNC = '/api/v1/packages/sync-china';

    private const URL =
        'https://waybill.example.test/synthetic/query';

    private const SECRET =
        'synthetic-internal-error-details-never-expose';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' => 'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => 'synthetic-controller-token',
            'china_waybill.max_attempts' => 1,
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.background_submission_enabled' => true,
        ]);

        $staff = User::create([
            'name' => 'Synthetic China Controller Admin',
            'email' => 'china-controller@example.test',
            'password' => Hash::make('Synthetic-Password-2026'),
            'role' => 'Super Admin',
            'permissions' => [],
            'is_active' => true,
        ]);

        $this->withToken(
            $staff->createToken('synthetic-test')->plainTextToken
        );
    }

    public function test_disabled_preview_does_not_contact_provider(): void
    {
        config(['china_waybill.mode' => 'disabled']);

        Http::fake();

        $this->getJson(self::PREVIEW)
            ->assertStatus(503)
            ->assertJsonPath('configured', false);

        Http::assertNothingSent();
    }

    public function test_disabled_package_sync_remains_fail_closed(): void
    {
        config([
            'hfl_erpnext_auto.china_sync_enabled' => false,
        ]);

        Http::fake();

        $this->postJson(self::SYNC, [])
            ->assertStatus(503);

        Http::assertNothingSent();

        $this->assertDatabaseCount('package_sync_logs', 0);
        $this->assertDatabaseCount('packages', 0);
    }

    public function test_invalid_inputs_are_rejected_before_http_requests(): void
    {
        Http::fake();

        $this->json('GET', self::PREVIEW, [
            'limit' => 101,
            'inside_no' => ['invalid'],
            'date_from' => 'invalid-date',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'limit',
                'inside_no',
                'date_from',
            ]);

        $this->postJson(self::SYNC, [
            'inside_no' => str_repeat('x', 256),
            'date_to' => 'invalid-date',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'inside_no',
                'date_to',
            ]);

        Http::assertNothingSent();

        $this->assertDatabaseCount('package_sync_logs', 0);
    }

    public function test_reversed_date_ranges_are_rejected(): void
    {
        Http::fake();

        $filters = [
            'date_from' => '2026-12-08',
            'date_to' => '2026-12-01',
        ];

        $this->json('GET', self::PREVIEW, $filters)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');

        $this->postJson(self::SYNC, $filters)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');

        Http::assertNothingSent();

        $this->assertDatabaseCount('package_sync_logs', 0);
    }

    public function test_preview_failure_hides_internal_exception_details(): void
    {
        Http::fake();

        $service = \Mockery::mock(ChinaWayBillService::class);

        $service->shouldReceive('query')
            ->once()
            ->andThrow(new RuntimeException(self::SECRET));

        $this->app->instance(
            ChinaWayBillService::class,
            $service
        );

        $response = $this->getJson(self::PREVIEW)
            ->assertStatus(502)
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'China API preview failed.'
            );

        $this->assertStringNotContainsString(
            self::SECRET,
            $response->getContent()
        );

        Http::assertNothingSent();
    }

    public function test_failed_sync_hides_details_from_response_and_log(): void
    {
        Http::fake();

        $service = \Mockery::mock(ChinaWayBillService::class);

        $service->shouldReceive('queryAll')
            ->once()
            ->andThrow(new RuntimeException(self::SECRET));

        $this->app->instance(
            ChinaWayBillService::class,
            $service
        );

        $accepted = $this->postJson(self::SYNC, [])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'queued');

        Http::assertNothingSent();

        $this->assertDatabaseCount('package_sync_logs', 0);

        $job = \Illuminate\Support\Facades\Queue::connection(
            'china-waybills'
        )->pop('china-waybills');

        $this->assertNotNull($job);

        try {
            $job->fire();
            $this->fail('Expected queued synchronization failure.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'China synchronization execution failed.',
                $e->getMessage()
            );

            $this->assertNull($e->getPrevious());
        }

        $response = $this->getJson(
            '/api/v1/china-sync/runs/' . $accepted->json('data.id')
        )->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_code', 'import_failed')
            ->assertJsonPath('data.result', null);

        $this->assertStringNotContainsString(
            self::SECRET,
            $response->getContent()
        );

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'failed',
            'message' => 'China API synchronization failed.',
            'failed_count' => 1,
        ]);

        $log = PackageSyncLog::firstOrFail();

        $this->assertStringNotContainsString(
            self::SECRET,
            $log->toJson()
        );

        $this->assertDatabaseCount('packages', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('containers', 0);

        Http::assertNothingSent();
    }

    public function test_row_failure_is_sanitized(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => 1,
                'data' => [
                    ['CustomerName' => self::SECRET],
                ],
            ]),
        ]);

        // A row without a waybill number must fail import.
        $accepted = $this->postJson(self::SYNC, [])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'queued');

        Http::assertNothingSent();

        $job = \Illuminate\Support\Facades\Queue::connection(
            'china-waybills'
        )->pop('china-waybills');

        $this->assertNotNull($job);

        $job->fire();

        $response = $this->getJson(
            '/api/v1/china-sync/runs/' . $accepted->json('data.id')
        )->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_code', 'all_rows_failed')
            ->assertJsonPath('data.result.failed', 1)
            ->assertJsonMissingPath('data.result.errors');

        $this->assertSame(
            ['China package row could not be imported.'],
            PackageSyncLog::firstOrFail()->errors
        );

        $this->assertStringNotContainsString(
            self::SECRET,
            $response->getContent()
        );

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'failed',
            'failed_count' => 1,
        ]);

        $this->assertStringNotContainsString(
            self::SECRET,
            PackageSyncLog::firstOrFail()->toJson()
        );

        $this->assertDatabaseCount('packages', 0);

        Http::assertSentCount(1);
    }

    public function test_valid_preview_preserves_request_and_response_contract(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => 1,
                'data' => [
                    ['Number' => 'SYNTHETIC-PREVIEW-001'],
                ],
            ]),
        ]);

        $query = http_build_query([
            'limit' => 10,
            'inside_no' => 'SYNTHETIC-CONTAINER',
        ]);

        $this->getJson(self::PREVIEW . '?' . $query)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath(
                'data.data.0.Number',
                'SYNTHETIC-PREVIEW-001'
            );

        Http::assertSent(
            fn (Request $request) =>
                $request->url() === self::URL &&
                (int) $request['limit'] === 10 &&
                $request['InsideNO'] === 'SYNTHETIC-CONTAINER'
        );

        Http::assertSentCount(1);
        $this->assertDatabaseCount('packages', 0);
    }
}
