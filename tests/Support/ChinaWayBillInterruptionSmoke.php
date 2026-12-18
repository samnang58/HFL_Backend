<?php

declare(strict_types=1);

use App\Jobs\ChinaWayBillSyncJob;
use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillRunImporter;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$scenario = $argv[1] ?? '';
$phase = $argv[2] ?? '';

check(
    in_array($scenario, ['timeout', 'crash'], true),
    'Unknown interruption scenario.'
);

$database = '/tmp/hfl-worker-' . $scenario . '.sqlite';
$marker = '/tmp/hfl-worker-' . $scenario . '.marker';

check(
    getenv('HFL_ISOLATED_INTERRUPTION_SMOKE') === '1'
    && getenv('APP_ENV') === 'testing'
    && getenv('DB_CONNECTION') === 'sqlite'
    && getenv('DB_DATABASE') === $database
    && !getenv('DB_URL')
    && !getenv('DATABASE_URL')
    && is_file($database)
    && !is_link($database),
    'Disposable synthetic database required.'
);

check(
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

check(
    $app->environment('testing')
    && DB::connection()->getDriverName() === 'sqlite'
    && DB::connection()->getDatabaseName() === $database,
    'Unexpected database connection.'
);

Http::preventStrayRequests();
Http::fake();

config([
    'china_waybill.background_submission_enabled' => false,
    'hfl_erpnext_auto.china_sync_enabled' => true,
    'china_waybill.mode' => 'real',
]);

function activeRun(): ChinaWayBillRun
{
    $run = ChinaWayBillRun::query()->sole();

    check(
        $run->status === 'running'
        && $run->active_slot === 'waybill'
        && $run->started_at !== null
        && $run->finished_at === null,
        'Interrupted run was unexpectedly finalized or unlocked.'
    );

    return $run;
}

function verifyNoDuplicateAdmission(): void
{
    config([
        'china_waybill.background_submission_enabled' => true,
    ]);

    $duplicate = app(
        ChinaWayBillSubmissionService::class
    )->submit([], 'cli');

    check(
        $duplicate === null
        && ChinaWayBillRun::query()->count() === 1,
        'Interrupted run did not block duplicate admission.'
    );

    config([
        'china_waybill.background_submission_enabled' => false,
    ]);

    echo "PASS: Active slot blocks duplicate admission.\n";
}

function verifyNoLogisticsWrites(): void
{
    foreach ([
        'customers',
        'packages',
        'containers',
        'package_sync_logs',
    ] as $table) {
        check(
            DB::table($table)->count() === 0,
            'Unexpected synthetic logistics record.'
        );
    }
}

function verifyFailedJob(string $exceptionClass): void
{
    $failed = DB::table('failed_jobs')->sole();

    check(
        $failed->queue === 'china-waybills'
        && str_contains(
            (string) $failed->exception,
            $exceptionClass
        ),
        'Unexpected failed-job classification.'
    );

    check(
        DB::table('jobs')
            ->where('queue', 'china-waybills')
            ->count() === 0,
        'Failed job remained in the active queue.'
    );
}

switch ($phase) {
    case 'seed':
        check(
            ChinaWayBillRun::query()->count() === 0
            && DB::table('jobs')->count() === 0
            && DB::table('failed_jobs')->count() === 0
            && !is_file($marker),
            'Synthetic database must be empty.'
        );

        // A synthetic table for transaction rollback testing.
        // Never added to application migrations.
        DB::statement(
            'CREATE TABLE hfl_interruption_probe (
                id INTEGER PRIMARY KEY,
                marker VARCHAR(50) NOT NULL
            )'
        );

        config([
            'china_waybill.background_submission_enabled' => true,
        ]);

        $run = app(
            ChinaWayBillSubmissionService::class
        )->submit([
            'inside_no' => 'SYNTHETIC-INTERRUPTION',
        ], 'cli');

        check(
            $run instanceof ChinaWayBillRun
            && $run->status === 'queued',
            'Synthetic submission failed.'
        );

        $job = new ChinaWayBillSyncJob($run->id);

        check(
            $job->timeout === 900
            && $job->tries === 1
            && $job->failOnTimeout === true
            && config(
                'queue.connections.china-waybills.retry_after'
            ) === 960,
            'Production execution contract changed.'
        );

        $record = DB::table('jobs')
            ->where('queue', 'china-waybills')
            ->sole();

        $payload = json_decode(
            $record->payload,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        check(
            ($payload['timeout'] ?? null) === 900
            && ($payload['maxTries'] ?? null) === 1
            && ($payload['failOnTimeout'] ?? null) === true,
            'Unexpected original job payload.'
        );

        if ($scenario === 'timeout') {
            // Only this disposable queue record receives
            // a shortened Laravel job timeout.
            $payload['timeout'] = 3;

            DB::table('jobs')
                ->where('id', $record->id)
                ->update([
                    'payload' => json_encode(
                        $payload,
                        JSON_THROW_ON_ERROR
                    ),
                ]);

            echo "Synthetic payload timeout: 3 seconds\n";
        }

        echo "Production timeout contract: 900/960 preserved.\n";
        echo "PASS: Synthetic interruption job prepared.\n";
        break;

    case 'work':
        check(
            !is_file($marker),
            'Execution marker already exists.'
        );

        $app->instance(
            ChinaWayBillRunImporter::class,
            new class($scenario, $marker)
                implements ChinaWayBillRunImporter
            {
                public function __construct(
                    private string $scenario,
                    private string $marker
                ) {}

                public function import(array $filters): array
                {
                    check(
                        ($filters['inside_no'] ?? null)
                            === 'SYNTHETIC-INTERRUPTION',
                        'Unexpected synthetic filters.'
                    );

                    activeRun();

                    $block = function (): void {
                        check(
                            file_put_contents(
                                $this->marker,
                                "entered\n",
                                FILE_APPEND
                            ) !== false,
                            'Cannot write execution marker.'
                        );

                        // The daemon alarm or test-only
                        // process termination must interrupt
                        // this deliberately blocked importer.
                        sleep(40);

                        throw new RuntimeException(
                            'Synthetic worker was not interrupted.'
                        );
                    };

                    if ($this->scenario === 'crash') {
                        DB::transaction(function () use ($block) {
                            DB::table(
                                'hfl_interruption_probe'
                            )->insert([
                                'marker' => 'uncommitted',
                            ]);

                            $block();
                        });
                    } else {
                        $block();
                    }

                    throw new RuntimeException(
                        'Unexpected importer continuation.'
                    );
                }
            }
        );

        // Daemon mode, NOT --once, so Laravel installs
        // its actual PCNTL job timeout handler.
        $exit = $kernel->call('china:work');

        echo $kernel->output();

        exit($exit);

    case 'verify':
        activeRun();

        check(
            is_file($marker)
            && file_get_contents($marker) === "entered\n",
            'Expected exactly one importer entry.'
        );

        check(
            DB::table('hfl_interruption_probe')->count() === 0,
            'Uncommitted database writes survived interruption.'
        );

        verifyNoLogisticsWrites();

        if ($scenario === 'timeout') {
            verifyFailedJob('TimeoutExceededException');

            echo "PASS: Laravel timeout failure recorded.\n";
            echo "PASS: Timed-out queue job removed.\n";
        } else {
            check(
                DB::table('failed_jobs')->count() === 0,
                'Unexpected failure record before reservation expiry.'
            );

            $job = DB::table('jobs')
                ->where('queue', 'china-waybills')
                ->sole();

            check(
                (int) $job->attempts === 1
                && $job->reserved_at !== null,
                'Interrupted reservation was not preserved.'
            );

            echo "PASS: Crashed worker reservation preserved.\n";
            echo "PASS: Uncommitted transaction rolled back.\n";
        }

        verifyNoDuplicateAdmission();

        echo "PASS: Interrupted run remains locked.\n";
        break;

    case 'expire':
        check($scenario === 'crash', 'Wrong scenario.');

        activeRun();

        // Simulate elapsed reservation time using only the
        // disposable database. No production clock changes.
        $updated = DB::table('jobs')
            ->where('queue', 'china-waybills')
            ->whereNotNull('reserved_at')
            ->where('attempts', 1)
            ->update([
                'reserved_at' => now()->getTimestamp() - 1200,
            ]);

        check(
            $updated === 1,
            'Expected exactly one expired reservation.'
        );

        echo "Synthetic reservation expiry: PREPARED\n";
        break;

    case 'retry':
        check($scenario === 'crash', 'Wrong scenario.');

        // Detect any unexpected second execution.
        $app->instance(
            ChinaWayBillRunImporter::class,
            new class($marker)
                implements ChinaWayBillRunImporter
            {
                public function __construct(
                    private string $marker
                ) {}

                public function import(array $filters): array
                {
                    file_put_contents(
                        $this->marker,
                        "unexpected-replay\n",
                        FILE_APPEND
                    );

                    throw new RuntimeException(
                        'Unexpected importer replay.'
                    );
                }
            }
        );

        $exit = $kernel->call('china:work', [
            '--once' => true,
        ]);

        echo $kernel->output();

        check(
            $exit === 0,
            'Expired reservation worker command failed.'
        );

        break;

    case 'verify-retry':
        check($scenario === 'crash', 'Wrong scenario.');

        activeRun();

        verifyFailedJob('MaxAttemptsExceededException');

        check(
            file_get_contents($marker) === "entered\n",
            'Importer executed more than once.'
        );

        check(
            DB::table('hfl_interruption_probe')->count() === 0,
            'Unexpected transaction probe records.'
        );

        verifyNoLogisticsWrites();
        verifyNoDuplicateAdmission();

        echo "PASS: Expired reservation did not replay import.\n";
        echo "PASS: Attempt limit recorded a failed job.\n";
        echo "PASS: Active slot still requires controlled recovery.\n";
        break;

    default:
        throw new RuntimeException('Unknown test phase.');
}

Http::assertNothingSent();

echo "Phase completed: $scenario/$phase\n";
