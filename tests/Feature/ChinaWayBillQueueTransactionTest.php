<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * Test-only payload. It must never be executed.
 */
final class SyntheticWayBillQueueProbe implements ShouldQueue
{
    public function __construct(
        public string $runId
    ) {}

    public function handle(): void
    {
        throw new LogicException(
            'Synthetic queue probe must not be executed.'
        );
    }
}

class ChinaWayBillQueueTransactionTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTION = 'china-waybills';
    private const QUEUE = 'china-waybills';

    /**
     * Test the proposed atomic submission boundary
     * using the real database queue driver.
     */
    private function enqueueProbe(
        array $filters = []
    ): ?ChinaWayBillRun {
        return DB::transaction(function () use ($filters) {
            $run = app(ChinaWayBillRunService::class)
                ->createQueued($filters, 'cli');

            if ($run === null) {
                return null;
            }

            Queue::connection(self::CONNECTION)->pushOn(
                self::QUEUE,
                new SyntheticWayBillQueueProbe($run->id)
            );

            return $run;
        });
    }

    public function test_dedicated_queue_configuration(): void
    {
        $this->assertSame([
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'china-waybills',
            'retry_after' => 960,
            'after_commit' => false,
        ], config('queue.connections.china-waybills'));

        $this->assertSame(
            'sync',
            config('queue.default')
        );

        $this->assertSame(
            'database',
            config('queue.connections.database.driver')
        );

        $this->assertInstanceOf(
            \Illuminate\Queue\DatabaseQueue::class,
            Queue::connection(self::CONNECTION)
        );
    }

    public function test_run_and_queue_job_are_saved_together(): void
    {
        $run = $this->enqueueProbe([
            'inside_no' => 'SYNTHETIC-FILTER-NOT-IN-PAYLOAD',
        ]);

        $this->assertNotNull($run);

        $this->assertDatabaseCount(
            'china_waybill_runs', 1
        );

        $this->assertDatabaseCount('jobs', 1);

        $this->assertDatabaseHas('china_waybill_runs', [
            'id' => $run->id,
            'status' => 'queued',
            'active_slot' => 'waybill',
        ]);

        $job = DB::table('jobs')->first();

        $this->assertSame(
            self::QUEUE,
            $job->queue
        );

        $this->assertSame(0, (int) $job->attempts);
        $this->assertNull($job->reserved_at);

        $payload = json_decode(
            $job->payload,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            SyntheticWayBillQueueProbe::class,
            $payload['displayName']
        );

        $this->assertStringContainsString(
            $run->id,
            $payload['data']['command']
        );

        $this->assertStringNotContainsString(
            'SYNTHETIC-FILTER-NOT-IN-PAYLOAD',
            $job->payload
        );

        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_rollback_removes_run_and_inserted_job(): void
    {
        try {
            DB::transaction(function () {
                $run = $this->enqueueProbe();

                $this->assertNotNull($run);

                $this->assertDatabaseCount(
                    'china_waybill_runs', 1
                );

                $this->assertDatabaseCount('jobs', 1);

                throw new RuntimeException(
                    'synthetic-rollback'
                );
            });

            $this->fail('Expected transaction rollback.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'synthetic-rollback',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'china_waybill_runs', 0
        );

        $this->assertDatabaseCount('jobs', 0);

        // The rolled-back run must not retain the active slot.
        $next = $this->enqueueProbe();

        $this->assertNotNull($next);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_queue_insert_failure_rolls_back_run_creation(): void
    {
        // Force a real SQL insertion error inside
        // the disposable test database.
        config([
            'queue.connections.china-waybills.table' =>
                'synthetic_missing_queue_table',
        ]);

        try {
            $this->enqueueProbe();

            $this->fail('Expected queue insertion failure.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'synthetic_missing_queue_table',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'china_waybill_runs', 0
        );

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_duplicate_active_run_does_not_enqueue_second_job(): void
    {
        $first = $this->enqueueProbe();

        $this->assertNotNull($first);

        $this->assertNull(
            $this->enqueueProbe([
                'inside_no' => 'SYNTHETIC-DIFFERENT-FILTER',
            ])
        );

        $this->assertDatabaseCount(
            'china_waybill_runs', 1
        );

        $this->assertDatabaseCount('jobs', 1);

        $this->assertSame(
            'queued',
            $first->fresh()->status
        );

        $this->assertTrue(
            app(ChinaWayBillRunService::class)
                ->claim($first->id)
        );

        $this->assertNull($this->enqueueProbe());

        $this->assertDatabaseCount(
            'china_waybill_runs', 1
        );

        $this->assertDatabaseCount('jobs', 1);
    }
}
