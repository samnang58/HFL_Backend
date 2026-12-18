<?php

namespace App\Console\Commands;

use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Console\Command;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class WorkChinaWayBills extends Command
{
    protected $signature =
        'china:work {--once : Process at most one queued job}';

    protected $description =
        'Run the dedicated China WayBill worker with fixed runtime settings';

    public const TIMEOUT_SECONDS = 900;
    public const ATTEMPTS = 1;
    public const SLEEP_SECONDS = 3;
    public const MAX_TIME_SECONDS = 3600;
    public const MEMORY_MB = 256;

    public function handle(): int
    {
        if (
            !extension_loaded('pcntl') ||
            !function_exists('pcntl_signal') ||
            !function_exists('pcntl_async_signals') ||
            !function_exists('pcntl_alarm')
        ) {
            $this->error(
                'China WayBill worker requires PCNTL support.'
            );

            return self::FAILURE;
        }

        $connection =
            ChinaWayBillSubmissionService::CONNECTION;

        $queueName =
            ChinaWayBillSubmissionService::QUEUE;

        $settings = config(
            'queue.connections.' . $connection
        );

        if (
            !ChinaWayBillSubmissionService::queueConfigurationValid(
                $settings
            )
            || $settings['retry_after'] <= self::TIMEOUT_SECONDS
        ) {
            $this->error(
                'China WayBill worker queue configuration is invalid.'
            );

            return self::FAILURE;
        }

        try {
            $queue = Queue::connection($connection);

            if (
                !$queue instanceof DatabaseQueue ||
                $queue->getDatabase() !== DB::connection()
            ) {
                $this->error(
                    'China WayBill worker database configuration is invalid.'
                );

                return self::FAILURE;
            }
        } catch (Throwable $e) {
            $this->error(
                'China WayBill worker preflight failed.'
            );

            return self::FAILURE;
        }

        // Admission governs new runs, not the execution of
        // already accepted jobs. Do not enable admission here.
        //
        // The job itself rechecks integration and requester
        // authorization before any provider import.

        $this->info(
            'Dedicated China WayBill worker preflight passed.'
        );

        return $this->call('queue:work', [
            'connection' => $connection,
            '--queue' => $queueName,
            '--tries' => self::ATTEMPTS,
            '--timeout' => self::TIMEOUT_SECONDS,
            '--sleep' => self::SLEEP_SECONDS,
            '--max-time' => self::MAX_TIME_SECONDS,
            '--memory' => self::MEMORY_MB,
            '--once' => (bool) $this->option('once'),
        ]);
    }
}
