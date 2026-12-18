<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Models\User;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChinaWayBillAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const URL =
        'https://waybill.example.test/synthetic/query';

    protected function setUp(): void
    {
        parent::setUp();

        // Explicit opt-in for isolated submission tests.
        config([
            'china_waybill.background_submission_enabled' => true,
        ]);

        Http::preventStrayRequests();

        Http::fake([
            self::URL => Http::response([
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
            'china_waybill.token' => 'synthetic-auth-test-token',
            'china_waybill.max_attempts' => 1,
            'hfl_erpnext_auto.china_sync_enabled' => true,
        ]);
    }

    private function makeSyncStaff(
        array $permissions = ['packages.manage'],
        bool $active = true
    ): User {
        return User::create([
            'name' => 'Synthetic Synchronization Staff',
            'email' => Str::uuid() . '@example.test',
            'password' => Hash::make('Synthetic-Test-Password'),
            'role' => 'Warehouse',
            'permissions' => $permissions,
            'is_active' => $active,
        ]);
    }

    private function submitStaffRun(
        User $staff
    ): ChinaWayBillRun {
        $run = app(ChinaWayBillSubmissionService::class)
            ->submit([], 'api', (int) $staff->id);

        $this->assertInstanceOf(
            ChinaWayBillRun::class,
            $run
        );

        $this->assertSame('queued', $run->status);
        $this->assertSame(
            (int) $staff->id,
            $run->requested_by
        );

        $this->assertDatabaseCount('jobs', 1);

        Http::assertNothingSent();

        return $run;
    }

    private function executeStoredJob(): void
    {
        $job = Queue::connection('china-waybills')
            ->pop('china-waybills');

        $this->assertNotNull($job);

        $job->fire();
    }

    private function assertRejectedRun(
        ChinaWayBillRun $run
    ): void {
        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);

        $this->assertSame(
            'requester_unauthorized',
            $stored->failure_code
        );

        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->result);
        $this->assertNotNull($stored->finished_at);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('package_sync_logs', 0);

        foreach ([
            'customers',
            'packages',
            'containers',
            'tracking_events',
            'container_tracking_events',
            'container_packages',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        Http::assertNothingSent();
    }

    public function test_submission_requires_active_authorized_staff(): void
    {
        $disabled = $this->makeSyncStaff(
            ['packages.manage'],
            false
        );

        $viewer = $this->makeSyncStaff([
            'packages.view',
        ]);

        $wildcard = $this->makeSyncStaff(['*']);

        foreach ([
            null,
            0,
            99999999,
            (int) $disabled->id,
            (int) $viewer->id,
            (int) $wildcard->id,
        ] as $id) {
            try {
                app(ChinaWayBillSubmissionService::class)
                    ->submit([], 'api', $id);

                $this->fail(
                    'Unauthorized submission must fail.'
                );
            } catch (AuthorizationException $exception) {
                $this->assertSame(
                    'China synchronization is not authorized.',
                    $exception->getMessage()
                );
            }
        }

        $this->assertDatabaseCount('china_waybill_runs', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('packages', 0);

        Http::assertNothingSent();
    }

    public function test_authorized_staff_run_executes_successfully(): void
    {
        $staff = $this->makeSyncStaff();

        $run = $this->submitStaffRun($staff);

        $this->executeStoredJob();

        $stored = $run->fresh();

        $this->assertSame('completed', $stored->status);
        $this->assertSame(0, $stored->result['received']);
        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->failure_code);

        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(1);
    }

    public function test_worker_rejects_disabled_requester(): void
    {
        $staff = $this->makeSyncStaff();

        $run = $this->submitStaffRun($staff);

        $staff->forceFill([
            'is_active' => false,
        ])->save();

        $this->executeStoredJob();

        $this->assertRejectedRun($run);
    }

    public function test_worker_rejects_revoked_permission(): void
    {
        $staff = $this->makeSyncStaff();

        $run = $this->submitStaffRun($staff);

        $staff->forceFill([
            'permissions' => ['packages.view'],
        ])->save();

        $this->executeStoredJob();

        $this->assertRejectedRun($run);
    }

    public function test_worker_rejects_deleted_requester(): void
    {
        $staff = $this->makeSyncStaff();

        $run = $this->submitStaffRun($staff);

        DB::table('users')
            ->where('id', $staff->id)
            ->delete();

        $this->executeStoredJob();

        $this->assertRejectedRun($run);
    }
}
