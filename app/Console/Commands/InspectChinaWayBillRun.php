<?php

namespace App\Console\Commands;

use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunProgress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class InspectChinaWayBillRun extends Command
{
    protected $signature = 'china:sync-status';

    protected $description =
        'Inspect China WayBill run and queue health without modifying data';

    private const QUEUE = 'china-waybills';

    private const WARNING_SECONDS = 960;

    public function handle(): int
    {
        $this->info('China WayBill synchronization diagnostics');
        $this->line('Diagnostic mode: READ ONLY');

        try {
            $connection = config(
                'queue.connections.china-waybills'
            );

            if (
                !is_array($connection) ||
                ($connection['driver'] ?? null) !== 'database' ||
                ($connection['queue'] ?? null) !== self::QUEUE ||
                ($connection['table'] ?? null) !== 'jobs' ||
                (int) ($connection['retry_after'] ?? 0)
                    !== self::WARNING_SECONDS ||
                (
                    ($connection['connection'] ?? null) !== null &&
                    $connection['connection'] !==
                        config('database.default')
                )
            ) {
                $this->error(
                    'Unexpected China WayBill queue configuration.'
                );

                return self::FAILURE;
            }

            $now = now()->getTimestamp();
            $cutoff = $now - self::WARNING_SECONDS;

            // Aggregate metadata only. Never retrieve payloads.
            $counts = DB::table('jobs')
                ->where('queue', self::QUEUE)
                ->selectRaw(
                    'COUNT(*) AS total,
                    SUM(CASE WHEN reserved_at IS NULL
                        AND available_at <= ?
                        THEN 1 ELSE 0 END) AS ready,
                    SUM(CASE WHEN reserved_at IS NULL
                        AND available_at > ?
                        THEN 1 ELSE 0 END) AS delayed,
                    SUM(CASE WHEN reserved_at IS NOT NULL
                        AND reserved_at > ?
                        THEN 1 ELSE 0 END) AS reserved,
                    SUM(CASE WHEN reserved_at IS NOT NULL
                        AND reserved_at <= ?
                        THEN 1 ELSE 0 END) AS expired',
                    [$now, $now, $cutoff, $cutoff]
                )->first();

            $total = (int) $counts->total;
            $ready = (int) $counts->ready;
            $delayed = (int) $counts->delayed;
            $reserved = (int) $counts->reserved;
            $expired = (int) $counts->expired;

            $run = ChinaWayBillRun::query()
                ->where(
                    'active_slot',
                    ChinaWayBillRun::ACTIVE_SLOT
                )
                ->first([
                    'id',
                    'status',
                    'progress_stage',
                    'fetched_rows',
                    'fetched_pages',
                    'created_at',
                    'started_at',
                    'updated_at',
                ]);

            $this->line(
                'Background admission: ' .
                (
                    config(
                        'china_waybill.background_submission_enabled'
                    ) === true
                    ? 'ENABLED'
                    : 'DISABLED'
                )
            );

            $this->line('Queue jobs: ' . $total);
            $this->line('Ready jobs: ' . $ready);
            $this->line('Delayed jobs: ' . $delayed);
            $this->line('Reserved jobs: ' . $reserved);
            $this->line('Expired reservations: ' . $expired);

            if ($run === null) {
                $this->line('Active run: NONE');

                if ($total > 0) {
                    $this->warn(
                        'Assessment: QUEUE_WITHOUT_ACTIVE_RUN'
                    );
                } else {
                    $this->line('Assessment: IDLE');
                }

                $this->printSafetyNotice();

                return self::SUCCESS;
            }

            if (
                !Str::isUuid((string) $run->id) ||
                !in_array(
                    $run->status,
                    [
                        ChinaWayBillRun::QUEUED,
                        ChinaWayBillRun::RUNNING,
                    ],
                    true
                )
            ) {
                $this->warn(
                    'Assessment: INCONSISTENT_ACTIVE_RUN'
                );

                $this->printSafetyNotice();

                return self::SUCCESS;
            }

            $progress =
                ChinaWayBillRunProgress::publicProgress($run);

            $this->line('Run ID: ' . $run->id);
            $this->line('Run status: ' . $run->status);
            $this->line('Progress stage: ' . $progress['stage']);

            $this->line(
                'Fetched rows: ' .
                ($progress['fetched_rows'] ?? 'UNKNOWN')
            );

            $this->line(
                'Fetched pages: ' .
                ($progress['fetched_pages'] ?? 'UNKNOWN')
            );

            $reference = $run->status === ChinaWayBillRun::RUNNING
                ? $run->started_at
                : $run->created_at;

            if (
                $reference === null ||
                $reference->getTimestamp() > $now
            ) {
                $this->warn(
                    'Assessment: INCONSISTENT_RUN_TIMESTAMP'
                );

                $this->printSafetyNotice();

                return self::SUCCESS;
            }

            $age = $now - $reference->getTimestamp();

            $this->line('Run age seconds: ' . $age);

            if ($total === 0) {
                $this->warn(
                    'Assessment: ACTIVE_RUN_WITHOUT_QUEUE_JOB'
                );
            } elseif ($total > 1) {
                $this->warn(
                    'Assessment: MULTIPLE_QUEUE_JOBS'
                );
            } elseif (
                $age >= self::WARNING_SECONDS ||
                $expired > 0
            ) {
                $this->warn(
                    'Assessment: POSSIBLE_INTERRUPTION'
                );
            } else {
                $this->line(
                    'Assessment: ACTIVE_MONITOR'
                );
            }

            $this->printSafetyNotice();

            return self::SUCCESS;
        } catch (Throwable $e) {
            // Preserve exception sanitization.
            $this->error(
                'China WayBill diagnostics could not be completed.'
            );

            return self::FAILURE;
        }
    }

    private function printSafetyNotice(): void
    {
        $this->line(
            'Queue observations do not establish worker liveness.'
        );

        $this->line('Automatic recovery: DISABLED');

        $this->line(
            'No jobs retried, deleted or released.'
        );

        $this->line(
            'No synchronization runs modified.'
        );
    }
}
