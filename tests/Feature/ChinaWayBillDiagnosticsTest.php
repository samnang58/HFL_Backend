<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChinaWayBillDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        config([
            'china_waybill.background_submission_enabled' => false,
        ]);
    }

    private function makeDiagnosticRun(): ChinaWayBillRun
    {
        $run = app(ChinaWayBillRunService::class)
            ->createQueued([
                'inside_no' => 'SYNTHETIC-PRIVATE-FILTER',
            ], 'cli');

        $this->assertInstanceOf(
            ChinaWayBillRun::class,
            $run
        );

        return $run;
    }

    private function addSyntheticQueueRecord(
        ?int $reservedAt = null,
        int $availableOffset = -10,
        string $queue = 'china-waybills'
    ): void {
        $now = now()->getTimestamp();

        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => json_encode([
                'synthetic' => 'DO-NOT-DISPLAY-PAYLOAD',
            ], JSON_THROW_ON_ERROR),
            'attempts' => $reservedAt === null ? 0 : 1,
            'reserved_at' => $reservedAt,
            'available_at' => $now + $availableOffset,
            'created_at' => $now - 20,
        ]);
    }

    private function diagnosticSnapshot(): array
    {
        $snapshot = [];

        foreach ([
            'china_waybill_runs',
            'jobs',
            'failed_jobs',
            'package_sync_logs',
            'customers',
            'packages',
            'containers',
            'tracking_events',
            'container_tracking_events',
            'container_packages',
        ] as $table) {
            $snapshot[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->map(static fn ($row) => (array) $row)
                ->all();
        }

        return $snapshot;
    }

    private function assertDiagnosticOutput(
        array $expectedLines,
        int $expectedExit = 0
    ): void {
        $before = $this->diagnosticSnapshot();

        // Execute the real console command, not ordered
        // PendingCommand output expectations.
        $exit = Artisan::call('china:sync-status');

        $output = Artisan::output();

        // Print actual output for synthetic test evidence.
        fwrite(
            STDERR,
            PHP_EOL .
            '===== ACTUAL DIAGNOSTIC OUTPUT =====' .
            PHP_EOL .
            $output .
            'Exit code: ' . $exit .
            PHP_EOL
        );

        // Verify safety independently of output ordering.
        $this->assertSame(
            $before,
            $this->diagnosticSnapshot(),
            'Diagnostic command modified database records.'
        );

        Http::assertNothingSent();

        $this->assertSame(
            $expectedExit,
            $exit,
            'Unexpected diagnostic exit code. Output: ' . $output
        );

        $lines = array_map(
            'trim',
            preg_split('/\R/', $output)
        );

        foreach ($expectedLines as $expectedLine) {
            $this->assertContains(
                $expectedLine,
                $lines,
                'Missing diagnostic line: ' .
                $expectedLine .
                PHP_EOL .
                $output
            );
        }

        $this->assertStringNotContainsString(
            'SYNTHETIC-PRIVATE-FILTER',
            $output
        );

        $this->assertStringNotContainsString(
            'DO-NOT-DISPLAY-PAYLOAD',
            $output
        );

        if ($expectedExit === 0) {
            foreach ([
                'Diagnostic mode: READ ONLY',
                'Automatic recovery: DISABLED',
                'Queue observations do not establish worker liveness.',
                'No jobs retried, deleted or released.',
                'No synchronization runs modified.',
            ] as $safetyLine) {
                $this->assertContains(
                    $safetyLine,
                    $lines
                );
            }

            $this->assertCount(
                1,
                array_filter(
                    $lines,
                    static fn (string $line): bool =>
                        str_starts_with($line, 'Assessment: ')
                )
            );
        }
    }

    public function test_idle_diagnostics_make_no_changes(): void
    {
        $this->assertDiagnosticOutput([
            'Background admission: DISABLED',
            'Queue jobs: 0',
            'Ready jobs: 0',
            'Delayed jobs: 0',
            'Reserved jobs: 0',
            'Expired reservations: 0',
            'Active run: NONE',
            'Assessment: IDLE',
        ]);
    }

    public function test_queued_run_is_inspected_without_private_data(): void
    {
        $run = $this->makeDiagnosticRun();

        $this->addSyntheticQueueRecord();

        // Unrelated queue must be excluded.
        $this->addSyntheticQueueRecord(
            null,
            -10,
            'default'
        );

        $this->assertDiagnosticOutput([
            'Queue jobs: 1',
            'Ready jobs: 1',
            'Delayed jobs: 0',
            'Reserved jobs: 0',
            'Expired reservations: 0',
            'Run ID: ' . $run->id,
            'Run status: queued',
            'Progress stage: queued',
            'Fetched rows: UNKNOWN',
            'Assessment: ACTIVE_MONITOR',
        ]);

        $this->assertSame(
            'waybill',
            $run->fresh()->active_slot
        );
    }

    public function test_old_queued_run_is_flagged_without_release(): void
    {
        $run = $this->makeDiagnosticRun();

        DB::table('china_waybill_runs')
            ->where('id', $run->id)
            ->update([
                'created_at' => now()->subSeconds(1200),
            ]);

        $this->addSyntheticQueueRecord();

        $this->assertDiagnosticOutput([
            'Run status: queued',
            'Assessment: POSSIBLE_INTERRUPTION',
        ]);

        $this->assertSame(
            'queued',
            $run->fresh()->status
        );

        $this->assertSame(
            'waybill',
            $run->fresh()->active_slot
        );
    }

    public function test_expired_running_reservation_does_not_unlock_run(): void
    {
        $run = $this->makeDiagnosticRun();

        $this->assertTrue(
            app(ChinaWayBillRunService::class)
                ->claim($run->id)
        );

        DB::table('china_waybill_runs')
            ->where('id', $run->id)
            ->update([
                'started_at' => now()->subSeconds(1200),
                'progress_stage' => 'importing',
                'fetched_rows' => 25,
                'fetched_pages' => 1,
            ]);

        $this->addSyntheticQueueRecord(
            now()->getTimestamp() - 1200
        );

        // The expected lines deliberately do not follow
        // the command's display ordering.
        $this->assertDiagnosticOutput([
            'Run status: running',
            'Progress stage: importing',
            'Fetched rows: 25',
            'Fetched pages: 1',
            'Queue jobs: 1',
            'Ready jobs: 0',
            'Reserved jobs: 0',
            'Expired reservations: 1',
            'Assessment: POSSIBLE_INTERRUPTION',
        ]);

        $this->assertSame(
            'running',
            $run->fresh()->status
        );

        $this->assertSame(
            'waybill',
            $run->fresh()->active_slot
        );
    }

    public function test_queue_inconsistencies_are_reported_without_mutation(): void
    {
        $run = $this->makeDiagnosticRun();

        $this->assertDiagnosticOutput([
            'Queue jobs: 0',
            'Assessment: ACTIVE_RUN_WITHOUT_QUEUE_JOB',
        ]);

        $this->addSyntheticQueueRecord();

        $this->addSyntheticQueueRecord(
            null,
            120
        );

        $this->assertDiagnosticOutput([
            'Queue jobs: 2',
            'Ready jobs: 1',
            'Delayed jobs: 1',
            'Assessment: MULTIPLE_QUEUE_JOBS',
        ]);

        $this->assertSame(
            'waybill',
            $run->fresh()->active_slot
        );

        // Test-only lifecycle setup.
        // The diagnostic command itself must not mutate it.
        $this->assertTrue(
            app(ChinaWayBillRunService::class)
                ->failQueued($run->id)
        );

        $this->assertDiagnosticOutput([
            'Active run: NONE',
            'Queue jobs: 2',
            'Assessment: QUEUE_WITHOUT_ACTIVE_RUN',
        ]);
    }

    public function test_unexpected_queue_configuration_fails_closed(): void
    {
        $run = $this->makeDiagnosticRun();

        config([
            'queue.connections.china-waybills.driver' => 'sync',
        ]);

        $this->assertDiagnosticOutput([
            'Diagnostic mode: READ ONLY',
            'Unexpected China WayBill queue configuration.',
        ], 1);

        $this->assertSame(
            'waybill',
            $run->fresh()->active_slot
        );
    }
}
