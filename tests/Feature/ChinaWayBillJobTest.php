<?php

namespace Tests\Feature;

use App\Jobs\ChinaWayBillSyncJob;
use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunImporter;
use App\Services\ChinaWayBillRunService;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

final class SyntheticWayBillRunImporter implements ChinaWayBillRunImporter
{
    public int $calls = 0;

    public array $lastFilters = [];

    public bool $shouldFail = false;

    public array $summary = [
        'received' => 3,
        'created' => 2,
        'updated' => 1,
        'failed' => 0,
    ];

    public function import(array $filters): array
    {
        $this->calls++;
        $this->lastFilters = $filters;

        if ($this->shouldFail) {
            throw new RuntimeException(
                'synthetic-sensitive-import-error'
            );
        }

        return $this->summary;
    }
}

class ChinaWayBillJobTest extends TestCase
{
    use RefreshDatabase;

    private SyntheticWayBillRunImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();

        // Explicit opt-in for isolated submission tests.
        config([
            'china_waybill.background_submission_enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake();

        config([
            'china_waybill.mode' => 'real',
            'hfl_erpnext_auto.china_sync_enabled' => true,
        ]);

        $this->importer = new SyntheticWayBillRunImporter();

        $this->app->instance(
            ChinaWayBillRunImporter::class,
            $this->importer
        );
    }

    private function submissionService(): ChinaWayBillSubmissionService
    {
        return app(ChinaWayBillSubmissionService::class);
    }

    private function lifecycleService(): ChinaWayBillRunService
    {
        return app(ChinaWayBillRunService::class);
    }

    private function makeSubmittedRun(
        array $filters = []
    ): ChinaWayBillRun {
        $run = $this->submissionService()
            ->submit($filters, 'cli');

        $this->assertInstanceOf(
            ChinaWayBillRun::class,
            $run
        );

        return $run;
    }

    private function executeSyntheticJob(string $id): void
    {
        (new ChinaWayBillSyncJob($id))
            ->handle($this->lifecycleService());
    }

    public function test_submission_fails_closed_without_integration_or_importer(): void
    {
        foreach ([
            [
                'china_waybill.mode' => 'disabled',
                'hfl_erpnext_auto.china_sync_enabled' => true,
            ],
            [
                'china_waybill.mode' => 'real',
                'hfl_erpnext_auto.china_sync_enabled' => false,
            ],
        ] as $settings) {
            config($settings);

            try {
                $this->submissionService()->submit([], 'cli');
                $this->fail('Disabled submission must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame(
                    'Background China synchronization is unavailable.',
                    $exception->getMessage()
                );
            }
        }

        config([
            'china_waybill.mode' => 'real',
            'hfl_erpnext_auto.china_sync_enabled' => true,
        ]);

        $this->app->offsetUnset(
            ChinaWayBillRunImporter::class
        );

        try {
            $this->submissionService()->submit([], 'cli');
            $this->fail('Missing importer must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Background China synchronization is unavailable.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('china_waybill_runs', 0);
        $this->assertDatabaseCount('jobs', 0);

        Http::assertNothingSent();
    }

    public function test_actual_submission_creates_one_job_without_filter_payload(): void
    {
        $run = $this->makeSubmittedRun([
            'inside_no' => 'SYNTHETIC-PRIVATE-FILTER',
        ]);

        $staff = \App\Models\User::create([
            'name' => 'Synthetic Queue Staff',
            'email' => 'queue-staff@example.test',
            'password' => bcrypt('Synthetic-Queue-Password'),
            'role' => 'Warehouse',
            'permissions' => ['packages.manage'],
            'is_active' => true,
        ]);

        $this->assertNull(
            $this->submissionService()
                ->submit([], 'api', (int) $staff->id)
        );

        $this->assertDatabaseCount('china_waybill_runs', 1);
        $this->assertDatabaseCount('jobs', 1);

        $record = DB::table('jobs')->first();

        $payload = json_decode(
            $record->payload,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            'china-waybills',
            $record->queue
        );

        $this->assertSame(
            ChinaWayBillSyncJob::class,
            $payload['displayName']
        );

        $this->assertSame(1, $payload['maxTries']);
        $this->assertSame(900, $payload['timeout']);

        $this->assertStringContainsString(
            $run->id,
            $payload['data']['command']
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-PRIVATE-FILTER',
            $record->payload
        );

        $this->assertSame(0, $this->importer->calls);

        Http::assertNothingSent();
    }

    public function test_real_submission_rolls_back_on_queue_insertion_failure(): void
    {
        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            \Illuminate\Support\Facades\DB::connection()
                ->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            \Illuminate\Support\Facades\DB::connection()
                ->getDatabaseName()
        );

        // Keep the production queue configuration valid.
        // Invalid configuration is tested separately in
        // ChinaWayBillQueuePolicyTest.
        $this->assertTrue(
            \App\Services\ChinaWayBillSubmissionService::queueConfigurationValid(
                config('queue.connections.china-waybills')
            )
        );

        $this->assertDatabaseCount('china_waybill_runs', 0);
        $this->assertDatabaseCount('jobs', 0);

        // Inject a genuine database insertion failure only
        // after the queued run exists in the transaction.
        \Illuminate\Support\Facades\DB::unprepared("
            CREATE TRIGGER synthetic_job_insert_rollback
            BEFORE INSERT ON jobs
            WHEN NEW.queue = 'china-waybills'
                AND EXISTS (
                    SELECT 1 FROM china_waybill_runs
                    WHERE status = 'queued'
                    AND active_slot = 'waybill'
                )
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'synthetic-job-insert-rollback'
                );
            END
        ");

        try {
            try {
                app(
                    \App\Services\ChinaWayBillSubmissionService::class
                )->submit([], 'cli');

                $this->fail(
                    'Expected a genuine queue insertion failure.'
                );
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString(
                    'synthetic-job-insert-rollback',
                    $e->getMessage()
                );
            }

            // The run and queue record must both be absent.
            $this->assertDatabaseCount('china_waybill_runs', 0);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            \Illuminate\Support\Facades\DB::unprepared(
                'DROP TRIGGER IF EXISTS synthetic_job_insert_rollback'
            );
        }

        // Rollback must not leave an occupied active slot.
        $run = app(
            \App\Services\ChinaWayBillSubmissionService::class
        )->submit([], 'cli');

        $this->assertInstanceOf(
            \App\Models\ChinaWayBillRun::class,
            $run
        );

        $this->assertSame('queued', $run->status);

        $this->assertDatabaseCount('china_waybill_runs', 1);
        $this->assertDatabaseCount('jobs', 1);

        $this->assertDatabaseHas('jobs', [
            'queue' => 'china-waybills',
        ]);
    }

    public function test_serialized_database_queue_job_executes_synthetic_importer(): void
    {
        $filters = [
            'inside_no' => 'SYNTHETIC-CONTAINER',
        ];

        $run = $this->makeSubmittedRun($filters);

        $job = Queue::connection('china-waybills')
            ->pop('china-waybills');

        $this->assertNotNull($job);

        // Execute only this synthetic job in the disposable
        // test process. No persistent worker is started.
        $job->fire();

        $this->assertSame(1, $this->importer->calls);
        $this->assertSame(
            $filters,
            $this->importer->lastFilters
        );

        $stored = $run->fresh();

        $this->assertSame('completed', $stored->status);
        $this->assertSame(
            $this->importer->summary,
            $stored->result
        );
        $this->assertNull($stored->active_slot);
        $this->assertNotNull($stored->started_at);
        $this->assertNotNull($stored->finished_at);

        $this->assertDatabaseCount('jobs', 0);

        Http::assertNothingSent();
    }

    public function test_duplicate_delivery_does_not_execute_or_release_active_run(): void
    {
        $run = $this->makeSubmittedRun();

        $this->assertTrue(
            $this->lifecycleService()->claim($run->id)
        );

        // Simulate a second delivery while the first
        // invocation owns the run.
        $this->executeSyntheticJob($run->id);

        $this->assertSame(0, $this->importer->calls);
        $this->assertSame('running', $run->fresh()->status);
        $this->assertSame(
            'waybill',
            $run->fresh()->active_slot
        );

        $this->assertTrue(
            $this->lifecycleService()->finish(
                $run->id,
                $this->importer->summary
            )
        );

        $next = $this->makeSubmittedRun();

        $this->executeSyntheticJob($run->id);

        $this->assertSame(0, $this->importer->calls);
        $this->assertSame('queued', $next->fresh()->status);
        $this->assertSame(
            'waybill',
            $next->fresh()->active_slot
        );

        Http::assertNothingSent();
    }

    public function test_worker_rechecks_integration_before_importing(): void
    {
        $run = $this->makeSubmittedRun();

        config([
            'hfl_erpnext_auto.china_sync_enabled' => false,
        ]);

        $this->executeSyntheticJob($run->id);

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame(
            'integration_disabled',
            $stored->failure_code
        );
        $this->assertNull($stored->active_slot);
        $this->assertSame(0, $this->importer->calls);

        Http::assertNothingSent();
    }

    public function test_worker_rejects_missing_importer_binding(): void
    {
        $run = $this->makeSubmittedRun();

        $this->app->offsetUnset(
            ChinaWayBillRunImporter::class
        );

        $this->executeSyntheticJob($run->id);

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame(
            'integration_disabled',
            $run->fresh()->failure_code
        );
        $this->assertNull($run->fresh()->active_slot);
        $this->assertSame(0, $this->importer->calls);
    }

    public function test_import_exception_is_sanitized_and_finalized(): void
    {
        $run = $this->makeSubmittedRun();

        $this->importer->shouldFail = true;

        try {
            $this->executeSyntheticJob($run->id);

            $this->fail('Expected import failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'China synchronization execution failed.',
                $exception->getMessage()
            );

            $this->assertNull($exception->getPrevious());
        }

        $stored = $run->fresh();

        $this->assertSame(1, $this->importer->calls);
        $this->assertSame('failed', $stored->status);
        $this->assertSame('import_failed', $stored->failure_code);
        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->result);

        $this->assertStringNotContainsString(
            'synthetic-sensitive-import-error',
            $stored->toJson()
        );
    }

    public function test_invalid_import_result_is_not_persisted(): void
    {
        $run = $this->makeSubmittedRun();

        $this->importer->summary['raw_response'] =
            'synthetic-sensitive-response';

        try {
            $this->executeSyntheticJob($run->id);

            $this->fail('Expected invalid result failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'China synchronization result is invalid.',
                $exception->getMessage()
            );

            $this->assertNull($exception->getPrevious());
        }

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame(
            'invalid_result',
            $stored->failure_code
        );
        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->result);

        $this->assertStringNotContainsString(
            'synthetic-sensitive-response',
            $stored->toJson()
        );
    }
}
