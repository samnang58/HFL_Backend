<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Models\Customer;
use App\Models\User;
use App\Services\ChinaWayBillRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChinaWayBillRunStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    private function makeStatusStaff(
        array $permissions = ['packages.manage'],
        bool $active = true,
        string $role = 'Warehouse'
    ): User {
        return User::create([
            'name' => 'Synthetic Status Staff',
            'email' => Str::uuid() . '@example.test',
            'password' => Hash::make('Synthetic-Test-Password'),
            'role' => $role,
            'permissions' => $permissions,
            'is_active' => $active,
        ]);
    }

    private function authenticateStatusStaff(
        User $user
    ): void {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withToken(
            $user->createToken('synthetic-status')
                ->plainTextToken
        );
    }

    private function makeStatusRun(
        User $staff
    ): ChinaWayBillRun {
        $run = app(ChinaWayBillRunService::class)
            ->createQueued([
                'inside_no' => 'SYNTHETIC-PRIVATE-FILTER',
            ], 'api', (int) $staff->id);

        $this->assertInstanceOf(
            ChinaWayBillRun::class,
            $run
        );

        return $run;
    }

    private function statusPath(string $id): string
    {
        return '/api/v1/china-sync/runs/' . $id;
    }

    public function test_owner_can_poll_lifecycle_without_private_fields(): void
    {
        $staff = $this->makeStatusStaff();
        $run = $this->makeStatusRun($staff);

        $this->authenticateStatusStaff($staff);

        $response = $this->getJson(
            $this->statusPath($run->id)
        )->assertOk()
            ->assertJsonPath('data.id', $run->id)
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.result', null);

        foreach ([
            'filters',
            'requested_by',
            'active_slot',
            'source',
        ] as $field) {
            $response->assertJsonMissingPath(
                'data.' . $field
            );
        }

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-PRIVATE-FILTER',
            $response->getContent()
        );

        $service = app(ChinaWayBillRunService::class);

        $this->assertTrue(
            $service->claim($run->id)
        );

        $this->getJson($this->statusPath($run->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.result', null);

        $this->assertTrue(
            $service->finish($run->id, [
                'received' => 3,
                'created' => 2,
                'updated' => 1,
                'failed' => 0,
            ])
        );

        $finished = $this->getJson(
            $this->statusPath($run->id)
        )->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.result.received', 3)
            ->assertJsonPath('data.result.created', 2)
            ->assertJsonPath('data.result.updated', 1)
            ->assertJsonPath('data.result.failed', 0)
            ->assertJsonPath('data.failure_code', null);

        $this->assertNotNull(
            $finished->json('data.finished_at')
        );

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('packages', 0);

        Http::assertNothingSent();
    }

    public function test_other_staff_cannot_discover_private_run(): void
    {
        $owner = $this->makeStatusStaff();
        $other = $this->makeStatusStaff();

        $run = $this->makeStatusRun($owner);

        $this->authenticateStatusStaff($other);

        $private = $this->getJson(
            $this->statusPath($run->id)
        )->assertNotFound();

        $missing = $this->getJson(
            $this->statusPath((string) Str::uuid())
        )->assertNotFound();

        $this->assertSame(
            $private->json(),
            $missing->json()
        );

        $this->getJson(
            $this->statusPath('not-a-valid-uuid')
        )->assertNotFound();

        $this->assertSame(
            'queued',
            $run->fresh()->status
        );

        Http::assertNothingSent();
    }

    public function test_status_rejects_guest_and_unauthorized_staff(): void
    {
        $owner = $this->makeStatusStaff();
        $run = $this->makeStatusRun($owner);

        $path = $this->statusPath($run->id);

        $this->getJson($path)->assertUnauthorized();

        foreach ([
            $this->makeStatusStaff(['packages.view']),
            $this->makeStatusStaff(['*']),
            $this->makeStatusStaff(['packages.manage'], false),
        ] as $staff) {
            $this->authenticateStatusStaff($staff);

            $this->getJson($path)->assertForbidden();
        }

        // Revoking permission also prevents the owner
        // from continuing to poll an existing run.
        $owner->forceFill([
            'permissions' => ['packages.view'],
        ])->save();

        $this->authenticateStatusStaff($owner);

        $this->getJson($path)->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_customer_account_cannot_poll_staff_run(): void
    {
        $owner = $this->makeStatusStaff();
        $run = $this->makeStatusRun($owner);

        $customer = Customer::create([
            'customer_id' => 'HFL99008',
            'customer_code' => 'HFL99008',
            'username' => 'synthetic-status-customer',
            'full_name' => 'Synthetic Status Customer',
            'status' => 'Active',
            'registration_date' => now()->toDateString(),
            'password' => Hash::make('Synthetic-Customer-Password'),
        ]);

        $this->withToken(
            $customer->createToken('synthetic-customer')
                ->plainTextToken
        );

        $this->getJson(
            $this->statusPath($run->id)
        )->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_super_admin_can_inspect_cli_and_other_staff_runs(): void
    {
        $owner = $this->makeStatusStaff();

        $admin = $this->makeStatusStaff(
            [],
            true,
            'Super Admin'
        );

        $run = $this->makeStatusRun($owner);
        $service = app(ChinaWayBillRunService::class);

        $this->authenticateStatusStaff($admin);

        $this->getJson($this->statusPath($run->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'queued');

        $this->assertTrue(
            $service->failQueued($run->id)
        );

        $cliRun = $service->createQueued([], 'cli');

        $this->assertInstanceOf(
            ChinaWayBillRun::class,
            $cliRun
        );

        $this->getJson($this->statusPath($cliRun->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'queued');

        $this->authenticateStatusStaff($owner);

        $this->getJson(
            $this->statusPath($cliRun->id)
        )->assertNotFound();

        $this->getJson($this->statusPath($run->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath(
                'data.failure_code',
                'dispatch_failed'
            );

        Http::assertNothingSent();
    }

    public function test_polling_quota_survives_staff_token_rotation(): void
    {
        $owner = $this->makeStatusStaff();
        $run = $this->makeStatusRun($owner);

        $this->authenticateStatusStaff($owner);

        $path = $this->statusPath($run->id);

        for ($i = 0; $i < 30; $i++) {
            $this->getJson($path)->assertOk();
        }

        $this->authenticateStatusStaff($owner);

        $this->getJson($path)
            ->assertStatus(429);

        // A different authorized staff account has
        // an independent quota.
        $admin = $this->makeStatusStaff(
            [],
            true,
            'Super Admin'
        );

        $this->authenticateStatusStaff($admin);

        $this->getJson($path)->assertOk();

        $this->assertDatabaseCount(
            'china_waybill_runs', 1
        );

        $this->assertSame(
            'queued',
            $run->fresh()->status
        );

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('packages', 0);

        Http::assertNothingSent();
    }

    public function test_authorized_status_exposes_progress_without_early_result(): void
    {
        $staff = $this->makeStatusStaff();
        $run = $this->makeStatusRun($staff);

        $this->authenticateStatusStaff($staff);

        $path = $this->statusPath($run->id);

        $runs = app(ChinaWayBillRunService::class);
        $progress = app(\App\Services\ChinaWayBillRunProgress::class);

        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.progress.stage', 'queued')
            ->assertJsonPath('data.progress.fetched_rows', null)
            ->assertJsonPath('data.result', null);

        $this->assertTrue($runs->claim($run->id));

        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.progress.stage', 'starting');

        $progress->begin($run->id);

        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.progress.stage', 'fetching')
            ->assertJsonPath('data.result', null);

        try {
            $progress->fetched($run->id, 2001, 20);
            $this->fail('Invalid progress must be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'China synchronization progress is invalid.',
                $e->getMessage()
            );
        }

        $this->assertSame(
            'fetching',
            $run->fresh()->progress_stage
        );

        $progress->fetched($run->id, 3, 1);

        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.progress.stage', 'importing')
            ->assertJsonPath('data.progress.fetched_rows', 3)
            ->assertJsonPath('data.progress.fetched_pages', 1)
            ->assertJsonPath('data.result', null)
            ->assertJsonMissingPath('data.filters')
            ->assertJsonMissingPath('data.active_slot')
            ->assertJsonMissingPath('data.requested_by');

        $this->assertTrue(
            $runs->finish($run->id, [
                'received' => 3,
                'created' => 2,
                'updated' => 1,
                'failed' => 0,
            ])
        );

        $before = $run->fresh()->getAttributes();

        try {
            $progress->fetched($run->id, 1, 1);
            $this->fail('Terminal run progress must be immutable.');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'China synchronization progress transition rejected.',
                $e->getMessage()
            );
        }

        $this->assertSame(
            $before,
            $run->fresh()->getAttributes()
        );

        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.progress.stage', 'completed')
            ->assertJsonPath('data.progress.fetched_rows', 3)
            ->assertJsonPath('data.result.created', 2);

        Http::assertNothingSent();
    }

}
