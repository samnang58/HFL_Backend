<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class ChinaWayBillRunLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function runService(): ChinaWayBillRunService
    {
        return app(ChinaWayBillRunService::class);
    }

    private function makeQueuedRun(): ChinaWayBillRun
    {
        $run = $this->runService()->createQueued([], 'cli');

        $this->assertInstanceOf(ChinaWayBillRun::class, $run);

        return $run;
    }

    private function makeSyncResult(
        int $created = 2,
        int $updated = 1,
        int $failed = 0
    ): array {
        return [
            'received' => $created + $updated + $failed,
            'created' => $created,
            'updated' => $updated,
            'failed' => $failed,
        ];
    }

    public function test_api_run_preserves_validated_origin_and_filters(): void
    {
        $run = $this->runService()->createQueued([
            'inside_no' => 'SYNTHETIC-CONTAINER',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-08',
        ], 'api', 123);

        $this->assertNotNull($run);
        $this->assertTrue(Str::isUuid($run->id));
        $this->assertSame('queued', $run->status);
        $this->assertSame('api', $run->source);
        $this->assertSame(123, $run->requested_by);
        $this->assertSame(
            'SYNTHETIC-CONTAINER',
            $run->fresh()->filters['inside_no']
        );
    }

    public function test_unapproved_filter_fields_are_rejected(): void
    {
        try {
            $this->runService()->createQueued([
                'token' => 'synthetic-secret',
            ], 'cli');

            $this->fail('Unexpected filter must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'filters',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount('china_waybill_runs', 0);
    }

    public function test_invalid_origins_and_reversed_dates_are_rejected(): void
    {
        foreach ([
            ['unknown', null],
            ['api', null],
            ['api', 0],
            ['cli', 123],
        ] as [$source, $requestedBy]) {
            try {
                $this->runService()->createQueued(
                    [],
                    $source,
                    $requestedBy
                );

                $this->fail('Invalid origin must be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(
                    'Invalid synchronization run origin.',
                    $exception->getMessage()
                );
            }
        }

        try {
            $this->runService()->createQueued([
                'date_from' => '2026-12-08',
                'date_to' => '2026-12-01',
            ], 'cli');

            $this->fail('Reversed dates must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'date_to',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount('china_waybill_runs', 0);
    }

    public function test_duplicate_active_runs_are_rejected(): void
    {
        $first = $this->makeQueuedRun();

        $this->assertNull(
            $this->runService()->createQueued([], 'api', 456)
        );

        $this->assertTrue(
            $this->runService()->claim($first->id)
        );

        $this->assertNull(
            $this->runService()->createQueued([], 'cli')
        );

        $this->assertDatabaseCount('china_waybill_runs', 1);
    }

    public function test_only_one_worker_can_claim_a_run(): void
    {
        $run = $this->makeQueuedRun();

        $this->assertTrue(
            $this->runService()->claim($run->id)
        );

        $startedAt = $run->fresh()->started_at;

        $this->assertNotNull($startedAt);

        $this->assertFalse(
            $this->runService()->claim($run->id)
        );

        $this->assertFalse(
            $this->runService()->claim((string) Str::uuid())
        );

        $this->assertSame('running', $run->fresh()->status);

        $this->assertTrue(
            $startedAt->equalTo($run->fresh()->started_at)
        );
    }

    public function test_completed_run_releases_active_slot(): void
    {
        $run = $this->makeQueuedRun();

        $this->assertTrue(
            $this->runService()->claim($run->id)
        );

        $summary = $this->makeSyncResult() + [
            'duplicates' => 1,
            'pages' => 1,
        ];

        $this->assertTrue(
            $this->runService()->finish($run->id, $summary)
        );

        $stored = $run->fresh();

        $this->assertSame('completed', $stored->status);
        $this->assertSame($summary, $stored->result);
        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->failure_code);
        $this->assertNotNull($stored->finished_at);

        $next = $this->makeQueuedRun();

        $this->assertNotSame($run->id, $next->id);
    }

    public function test_partial_result_is_not_marked_completed(): void
    {
        $run = $this->makeQueuedRun();

        $this->assertTrue(
            $this->runService()->claim($run->id)
        );

        $this->assertTrue(
            $this->runService()->finish(
                $run->id,
                $this->makeSyncResult(2, 1, 1)
            )
        );

        $stored = $run->fresh();

        $this->assertSame('partial', $stored->status);
        $this->assertSame(1, $stored->result['failed']);
        $this->assertNull($stored->active_slot);
        $this->assertTrue($stored->isTerminal());
    }

    public function test_all_failed_rows_produce_failed_terminal_state(): void
    {
        $run = $this->makeQueuedRun();

        $this->assertTrue(
            $this->runService()->claim($run->id)
        );

        $this->assertTrue(
            $this->runService()->finish(
                $run->id,
                $this->makeSyncResult(0, 0, 3)
            )
        );

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame(
            'all_rows_failed',
            $stored->failure_code
        );
        $this->assertSame(3, $stored->result['failed']);
        $this->assertNull($stored->active_slot);
    }

    public function test_terminal_runs_cannot_overwrite_new_active_runs(): void
    {
        $first = $this->makeQueuedRun();

        $this->assertFalse(
            $this->runService()->finish(
                $first->id,
                $this->makeSyncResult()
            )
        );

        $this->assertTrue(
            $this->runService()->claim($first->id)
        );

        $this->assertTrue(
            $this->runService()->finish(
                $first->id,
                $this->makeSyncResult()
            )
        );

        $next = $this->makeQueuedRun();

        $this->assertFalse(
            $this->runService()->claim($first->id)
        );

        $this->assertFalse(
            $this->runService()->failQueued($first->id)
        );

        $this->assertFalse(
            $this->runService()->failRunning(
                $first->id,
                'worker_failed'
            )
        );

        $this->assertFalse(
            $this->runService()->finish(
                $first->id,
                $this->makeSyncResult(9, 0, 0)
            )
        );

        $this->assertSame(
            $this->makeSyncResult(),
            $first->fresh()->result
        );

        $this->assertSame(
            'queued',
            $next->fresh()->status
        );

        $this->assertSame(
            'waybill',
            $next->fresh()->active_slot
        );
    }

    public function test_invalid_results_keep_run_active(): void
    {
        $run = $this->makeQueuedRun();

        $this->assertTrue(
            $this->runService()->claim($run->id)
        );

        $valid = $this->makeSyncResult();

        foreach ([
            [],
            $valid + ['raw_response' => 'synthetic-secret'],
            array_replace($valid, ['failed' => -1]),
            array_replace($valid, ['created' => '2']),
            array_replace($valid, ['received' => 99]),
            $valid + ['duplicates' => 99],
        ] as $summary) {
            try {
                $this->runService()->finish(
                    $run->id,
                    $summary
                );

                $this->fail('Invalid result must be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame(
                    '',
                    $exception->getMessage()
                );
            }
        }

        $stored = $run->fresh();

        $this->assertSame('running', $stored->status);
        $this->assertSame('waybill', $stored->active_slot);
        $this->assertNull($stored->result);
        $this->assertNull($stored->finished_at);
    }

    public function test_failure_transitions_respect_expected_state(): void
    {
        $queued = $this->makeQueuedRun();

        $this->assertFalse(
            $this->runService()->failRunning(
                $queued->id,
                'worker_failed'
            )
        );

        $this->assertTrue(
            $this->runService()->failQueued($queued->id)
        );

        $this->assertSame(
            'dispatch_failed',
            $queued->fresh()->failure_code
        );

        $this->assertNull($queued->fresh()->active_slot);

        $running = $this->makeQueuedRun();

        $this->assertTrue(
            $this->runService()->claim($running->id)
        );

        $this->assertFalse(
            $this->runService()->failQueued($running->id)
        );

        try {
            $this->runService()->failRunning(
                $running->id,
                'synthetic-secret'
            );

            $this->fail('Unapproved failure code must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Invalid synchronization failure code.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            'running',
            $running->fresh()->status
        );

        $this->assertTrue(
            $this->runService()->failRunning(
                $running->id,
                'worker_failed'
            )
        );

        $stored = $running->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame('worker_failed', $stored->failure_code);
        $this->assertNull($stored->active_slot);
        $this->assertNotNull($stored->finished_at);

        $this->assertFalse(
            $this->runService()->failRunning(
                $running->id,
                'timeout'
            )
        );

        $this->assertSame(
            'worker_failed',
            $running->fresh()->failure_code
        );
    }
}
