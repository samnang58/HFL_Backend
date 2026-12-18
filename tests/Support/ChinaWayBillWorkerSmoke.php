<?php

declare(strict_types=1);

use App\Jobs\ChinaWayBillSyncJob;
use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunImporter;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// This runner is intentionally restricted to a disposable
// test container and a dedicated synthetic database file.

$database = '/tmp/hfl-waybill-worker-smoke.sqlite';
$marker = '/tmp/hfl-waybill-worker-import-called';

function requireCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

requireCheck(
    getenv('HFL_ISOLATED_WORKER_SMOKE') === '1'
    && getenv('APP_ENV') === 'testing'
    && getenv('DB_CONNECTION') === 'sqlite'
    && getenv('DB_DATABASE') === $database
    && !getenv('DB_URL')
    && !getenv('DATABASE_URL')
    && is_file($database),
    'Isolated worker smoke environment required.'
);

requireCheck(
    PHP_SAPI === 'cli'
    && getcwd() === '/app'
    && !is_file('/app/.env')
    && !is_file('/app/.env.testing')
    && !is_file('/app/bootstrap/cache/config.php'),
    'Unexpected application environment.'
);

require '/app/vendor/autoload.php';

$app = require '/app/bootstrap/app.php';

$kernel = $app->make(Kernel::class);

$kernel->bootstrap();

requireCheck(
    $app->environment('testing')
    && DB::connection()->getDriverName() === 'sqlite'
    && DB::connection()->getDatabaseName() === $database,
    'Synthetic SQLite connection required.'
);

Http::preventStrayRequests();
Http::fake();

function verifyOtherQueues(): void
{
    $rows = DB::table('jobs')
        ->where('queue', '!=', 'china-waybills')
        ->orderBy('queue')
        ->get();

    requireCheck(
        $rows->count() === 3,
        'Unexpected unrelated queue record count.'
    );

    requireCheck(
        $rows->pluck('queue')->all() === [
            'china-customers',
            'default',
            'telegram-notifications',
        ],
        'Unexpected unrelated queue names.'
    );

    foreach ($rows as $row) {
        requireCheck(
            (int) $row->attempts === 0
            && $row->reserved_at === null
            && (int) $row->available_at === 1
            && (int) $row->created_at === 1
            && $row->payload === '{"synthetic_sentinel":true}',
            'An unrelated queue record was modified.'
        );
    }
}

function assertQueuedRun(): ChinaWayBillRun
{
    $run = ChinaWayBillRun::query()->sole();

    requireCheck(
        $run->status === 'queued'
        && $run->active_slot === 'waybill',
        'Expected an unchanged queued run.'
    );

    requireCheck(
        DB::table('jobs')
            ->where('queue', 'china-waybills')
            ->whereNull('reserved_at')
            ->where('attempts', 0)
            ->count() === 1,
        'Expected an untouched dedicated queue record.'
    );

    return $run;
}

$phase = $argv[1] ?? '';

switch ($phase) {
    case 'seed':
        requireCheck(
            ChinaWayBillRun::query()->count() === 0
            && DB::table('jobs')->count() === 0
            && !is_file($marker),
            'Synthetic database is not empty.'
        );

        config([
            'china_waybill.background_submission_enabled' => true,
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.mode' => 'real',
        ]);

        // Deliberately invalid synthetic payloads belonging
        // to OTHER queues. These must never be reserved.
        foreach ([
            'default',
            'china-customers',
            'telegram-notifications',
        ] as $queue) {
            DB::table('jobs')->insert([
                'queue' => $queue,
                'payload' => '{"synthetic_sentinel":true}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => 1,
                'created_at' => 1,
            ]);
        }

        $run = app(ChinaWayBillSubmissionService::class)
            ->submit([
                'inside_no' => 'SYNTHETIC-WORKER-SMOKE',
            ], 'cli');

        requireCheck(
            $run instanceof ChinaWayBillRun,
            'Synthetic admission failed.'
        );

        assertQueuedRun();
        verifyOtherQueues();

        requireCheck(
            DB::table('jobs')->count() === 4,
            'Expected four queue records.'
        );

        echo "PASS: Real queue submission created one synthetic run.\n";
        echo "PASS: Three unrelated queue records prepared.\n";
        break;

    case 'reject':
        assertQueuedRun();
        verifyOtherQueues();

        config([
            'queue.connections.china-waybills.queue' => 'default',
        ]);

        $exit = $kernel->call('china:work', [
            '--once' => true,
        ]);

        echo $kernel->output();

        requireCheck(
            $exit === 1,
            'Invalid worker configuration was not rejected.'
        );

        assertQueuedRun();
        verifyOtherQueues();

        requireCheck(
            DB::table('jobs')->count() === 4,
            'Rejected worker changed queue records.'
        );

        echo "PASS: Invalid worker routing rejected without reservation.\n";
        break;

    case 'work':
        assertQueuedRun();
        verifyOtherQueues();

        config([
            'china_waybill.background_submission_enabled' => false,
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.mode' => 'real',
        ]);

        requireCheck(
            !ChinaWayBillSubmissionService::admissionEnabled(),
            'New admission should remain disabled.'
        );

        // This binding exists only in the smoke-test process.
        // The real queue job, worker, claim and finalization
        // code execute normally; no real provider is used.

        $app->instance(
            ChinaWayBillRunImporter::class,
            new class implements ChinaWayBillRunImporter {
                public function import(array $filters): array
                {
                    requireCheck(
                        ($filters['inside_no'] ?? null)
                            === 'SYNTHETIC-WORKER-SMOKE',
                        'Unexpected synthetic filters.'
                    );

                    $run = ChinaWayBillRun::query()->sole();

                    requireCheck(
                        $run->status === 'running',
                        'Worker did not claim the run.'
                    );

                    requireCheck(
                        file_put_contents(
                            '/tmp/hfl-waybill-worker-import-called',
                            'synthetic-import-executed'
                        ) !== false,
                        'Unable to write synthetic execution marker.'
                    );

                    return [
                        'received' => 0,
                        'created' => 0,
                        'updated' => 0,
                        'failed' => 0,
                    ];
                }
            }
        );

        $exit = $kernel->call('china:work', [
            '--once' => true,
        ]);

        echo $kernel->output();

        requireCheck(
            $exit === 0,
            'Dedicated worker command failed.'
        );

        echo "PASS: Actual Laravel worker executed in a separate PHP process.\n";
        break;

    case 'verify':
        $run = ChinaWayBillRun::query()->sole();

        requireCheck(
            $run->status === 'completed'
            && $run->active_slot === null
            && $run->started_at !== null
            && $run->finished_at !== null,
            'Expected a terminal completed run.'
        );

        requireCheck(
            ($run->result['received'] ?? null) === 0
            && ($run->result['created'] ?? null) === 0
            && ($run->result['updated'] ?? null) === 0
            && ($run->result['failed'] ?? null) === 0,
            'Unexpected synthetic terminal result.'
        );

        requireCheck(
            is_file($marker)
            && file_get_contents($marker)
                === 'synthetic-import-executed',
            'Synthetic importer was not executed.'
        );

        requireCheck(
            DB::table('jobs')
                ->where('queue', 'china-waybills')
                ->count() === 0,
            'Dedicated job was not removed after completion.'
        );

        requireCheck(
            DB::table('failed_jobs')->count() === 0,
            'Unexpected failed queue job.'
        );

        verifyOtherQueues();

        requireCheck(
            DB::table('jobs')->count() === 3,
            'Unexpected remaining queue record count.'
        );

        foreach ([
            'customers',
            'packages',
            'containers',
            'package_sync_logs',
        ] as $table) {
            requireCheck(
                DB::table($table)->count() === 0,
                'Unexpected logistics record in synthetic database.'
            );
        }

        echo "PASS: Accepted run completed while new admission was disabled.\n";
        echo "PASS: Terminal result persisted across PHP processes.\n";
        echo "PASS: Active slot released after successful completion.\n";
        echo "PASS: Completed job removed from dedicated queue.\n";
        echo "PASS: All three unrelated queues remained unchanged.\n";
        echo "PASS: No failed jobs or logistics records created.\n";
        break;

    default:
        throw new RuntimeException(
            'Unknown worker smoke phase.'
        );
}

Http::assertNothingSent();

echo "Phase completed: " . $phase . PHP_EOL;
