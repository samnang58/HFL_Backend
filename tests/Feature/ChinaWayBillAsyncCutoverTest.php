<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChinaWayBillAsyncCutoverTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC = '/api/v1/packages/sync-china';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Http::fake([
            'https://waybill.example.test/synthetic/query' =>
                Http::response([
                    'code' => 0,
                    'count' => 0,
                    'data' => [],
                ]),
        ]);

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' =>
                'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' =>
                'synthetic-cutover-test-token',
            'china_waybill.max_attempts' => 1,
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.background_submission_enabled' => true,
        ]);
    }

    private function authenticateSyncStaff(
        array $permissions = ['packages.manage'],
        bool $active = true
    ): User {
        $staff = User::create([
            'name' => 'Synthetic Cutover Staff',
            'email' => Str::uuid() . '@example.test',
            'password' => Hash::make('Synthetic-Test-Password'),
            'role' => 'Warehouse',
            'permissions' => $permissions,
            'is_active' => $active,
        ]);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withToken(
            $staff->createToken('synthetic-cutover')
                ->plainTextToken
        );

        return $staff;
    }

    private function assertNoImport(): void
    {
        foreach ([
            'customers',
            'packages',
            'containers',
            'tracking_events',
            'container_tracking_events',
            'container_packages',
            'package_sync_logs',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        Http::assertNothingSent();
    }

    public function test_api_accepts_run_and_cli_cannot_enqueue_duplicate(): void
    {
        $staff = $this->authenticateSyncStaff();

        $filters = [
            'inside_no' => 'SYNTHETIC-CUTOVER-CONT',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-08',
        ];

        $response = $this->postJson(self::SYNC, $filters)
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.result', null)
            ->assertJsonMissingPath('data.filters')
            ->assertJsonMissingPath('data.requested_by')
            ->assertJsonMissingPath('data.active_slot');

        $id = $response->json('data.id');

        $this->assertTrue(Str::isUuid($id));

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $run = ChinaWayBillRun::query()
            ->findOrFail($id);

        $this->assertSame('api', $run->source);

        $this->assertSame(
            (int) $staff->id,
            $run->requested_by
        );

        foreach ($filters as $key => $value) {
            $this->assertSame(
                $value,
                $run->filters[$key]
            );
        }

        $this->assertDatabaseCount('jobs', 1);

        $this->assertNoImport();

        $this->artisan('china:sync')
            ->assertExitCode(0);

        $this->assertDatabaseCount(
            'china_waybill_runs', 1
        );

        $this->assertDatabaseCount('jobs', 1);

        $this->assertNoImport();

        $this->getJson('/api/v1/china-sync/runs/' . $id)
            ->assertOk()
            ->assertJsonPath('data.status', 'queued');

        $job = Queue::connection('china-waybills')
            ->pop('china-waybills');

        $this->assertNotNull($job);

        $job->fire();

        $this->getJson('/api/v1/china-sync/runs/' . $id)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.result.received', 0);

        $this->assertNull($run->fresh()->active_slot);
        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(1);
    }

    public function test_cli_submission_blocks_duplicate_api_run(): void
    {
        $this->authenticateSyncStaff();

        $this->artisan('china:sync', [
            '--container' => 'SYNTHETIC-CLI-CONT',
        ])->assertExitCode(0);

        $run = ChinaWayBillRun::query()->firstOrFail();

        $this->assertSame('cli', $run->source);
        $this->assertSame('queued', $run->status);
        $this->assertNull($run->requested_by);

        $this->assertSame(
            'SYNTHETIC-CLI-CONT',
            $run->filters['inside_no']
        );

        $response = $this->postJson(self::SYNC, [])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertStringNotContainsString(
            $run->id,
            $response->getContent()
        );

        $this->assertDatabaseCount(
            'china_waybill_runs', 1
        );

        $this->assertDatabaseCount('jobs', 1);

        $this->assertNoImport();
    }

    public function test_admission_and_integration_flags_fail_closed(): void
    {
        $this->authenticateSyncStaff();

        foreach ([
            'china_waybill.background_submission_enabled' => false,
            'hfl_erpnext_auto.china_sync_enabled' => false,
            'china_waybill.mode' => 'disabled',
        ] as $key => $value) {
            $original = config($key);

            config([$key => $value]);

            $this->postJson(self::SYNC, [])
                ->assertStatus(503);

            $this->artisan('china:sync')
                ->assertExitCode(1);

            config([$key => $original]);
        }

        $this->assertDatabaseCount(
            'china_waybill_runs', 0
        );

        $this->assertDatabaseCount('jobs', 0);

        $this->assertNoImport();
    }

    public function test_queue_insertion_failure_returns_safe_error_and_rolls_back(): void
    {
        $this->authenticateSyncStaff();

        config([
            'queue.connections.china-waybills.table' =>
                'synthetic_missing_queue_table',
        ]);

        $response = $this->postJson(self::SYNC, [])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'China synchronization could not be queued.'
            );

        $this->assertStringNotContainsString(
            'synthetic_missing_queue_table',
            $response->getContent()
        );

        $this->assertDatabaseCount(
            'china_waybill_runs', 0
        );

        $this->assertDatabaseCount('jobs', 0);

        $this->assertNoImport();
    }

    public function test_guest_unauthorized_and_invalid_requests_create_no_jobs(): void
    {
        $this->postJson(self::SYNC, [])
            ->assertUnauthorized();

        $this->authenticateSyncStaff(['packages.view']);

        $this->postJson(self::SYNC, [])
            ->assertForbidden();

        $this->authenticateSyncStaff(
            ['packages.manage'],
            false
        );

        $this->postJson(self::SYNC, [])
            ->assertForbidden();

        $this->authenticateSyncStaff();

        $this->postJson(self::SYNC, [
            'inside_no' => str_repeat('x', 256),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('inside_no');

        $this->artisan('china:sync', [
            '--container' => str_repeat('x', 256),
        ])->assertExitCode(2);

        $this->assertDatabaseCount(
            'china_waybill_runs', 0
        );

        $this->assertDatabaseCount('jobs', 0);

        $this->assertNoImport();
    }
}
