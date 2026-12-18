<?php

declare(strict_types=1);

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

$database = '/tmp/hfl-graceful-worker.sqlite';
$phase = $argv[1] ?? '';
$number = (int) ($argv[2] ?? 0);

check(
    in_array($number, [1, 2, 3], true),
    'Unexpected synthetic run number.'
);

$marker = '/tmp/hfl-graceful-' . $number . '.ready';
$gate = '/tmp/hfl-graceful-' . $number . '.release';

check(
    getenv('HFL_ISOLATED_GRACEFUL_SMOKE') === '1'
    && getenv('APP_ENV') === 'testing'
    && getenv('DB_CONNECTION') === 'sqlite'
    && getenv('DB_DATABASE') === $database
    && getenv('CACHE_STORE') === 'file'
    && !getenv('DB_URL')
    && !getenv('DATABASE_URL')
    && is_file($database)
    && !is_link($database),
    'Disposable worker environment required.'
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
    && DB::connection()->getDatabaseName() === $database
    && config('cache.default') === 'file',
    'Unexpected synthetic runtime configuration.'
);

Http::preventStrayRequests();
Http::fake();

config([
    'china_waybill.background_submission_enabled' => false,
    'hfl_erpnext_auto.china_sync_enabled' => true,
    'china_waybill.mode' => 'real',
]);

function verifyOtherQueues(): void
{
    $rows = DB::table('jobs')
        ->where('queue', '!=', 'china-waybills')
        ->orderBy('queue')
        ->get();

    check(
        $rows->pluck('queue')->all() === [
            'china-customers',
            'default',
            'telegram-notifications',
        ],
        'Unexpected unrelated queue inventory.'
    );

    foreach ($rows as $row) {
        check(
            (int) $row->attempts === 0
            && $row->reserved_at === null
            && (int) $row->available_at === 1
            && (int) $row->created_at === 1
            && $row->payload === '{"synthetic_sentinel":true}',
            'Unrelated queue record was changed.'
        );
    }
}

function verifyCompletedRuns(int $expected): void
{
    $runs = ChinaWayBillRun::query()
        ->where('status', 'completed')
        ->get();

    check(
        $runs->count() === $expected,
        'Unexpected completed run count.'
    );

    foreach ($runs as $run) {
        check(
            $run->active_slot === null
            && $run->started_at !== null
            && $run->finished_at !== null,
            'Invalid completed run lifecycle.'
        );

        foreach ([
            'received',
            'created',
            'updated',
            'failed',
        ] as $field) {
            check(
                ($run->result[$field] ?? null) === 0,
                'Unexpected synthetic result counter.'
            );
        }
    }
}

switch ($phase) {
    case 'seed':
        check(
            !is_file($marker)
            && !is_file($gate),
            'Unexpected existing process marker.'
        );

        check(
            ChinaWayBillRun::query()->count() === $number - 1
            && DB::table('jobs')
                ->where('queue', 'china-waybills')
                ->count() === 0
            && DB::table('failed_jobs')->count() === 0,
            'Unexpected state before synthetic admission.'
        );

        verifyCompletedRuns($number - 1);

        if ($number === 1) {
            check(
                DB::table('jobs')->count() === 0,
                'Synthetic database is not empty.'
            );

            DB::statement(
                'CREATE TABLE hfl_graceful_probe (
                    run_number INTEGER PRIMARY KEY,
                    marker VARCHAR(50) NOT NULL
                )'
            );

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
        }

        verifyOtherQueues();

        check(
            DB::table('hfl_graceful_probe')->count()
                === $number - 1,
            'Unexpected previous transaction records.'
        );

        config([
            'china_waybill.background_submission_enabled' => true,
        ]);

        $run = app(
            ChinaWayBillSubmissionService::class
        )->submit([
            'inside_no' => 'SYNTHETIC-GRACEFUL-' . $number,
        ], 'cli');

        check(
            $run instanceof ChinaWayBillRun
            && $run->status === 'queued'
            && $run->active_slot === 'waybill',
            'Unable to admit synthetic run.'
        );

        echo "PASS: Synthetic run $number admitted.\n";

        break;

    case 'work':
        check(
            !is_file($marker),
            'Unexpected existing importer marker.'
        );

        check(
            !ChinaWayBillSubmissionService::admissionEnabled(),
            'New admission must remain disabled.'
        );

        $app->instance(
            ChinaWayBillRunImporter::class,
            new class($number, $marker, $gate)
                implements ChinaWayBillRunImporter
            {
                public function __construct(
                    private int $number,
                    private string $marker,
                    private string $gate
                ) {}

                public function import(array $filters): array
                {
                    check(
                        ($filters['inside_no'] ?? null)
                            === 'SYNTHETIC-GRACEFUL-' . $this->number,
                        'Unexpected synthetic filters.'
                    );

                    $run = ChinaWayBillRun::query()
                        ->where('active_slot', 'waybill')
                        ->sole();

                    check(
                        $run->status === 'running',
                        'Worker did not claim run.'
                    );

                    DB::transaction(function (): void {
                        DB::table('hfl_graceful_probe')
                            ->insert([
                                'run_number' => $this->number,
                                'marker' => 'committed-once',
                            ]);

                        check(
                            file_put_contents(
                                $this->marker,
                                "entered\n",
                                FILE_APPEND
                            ) !== false,
                            'Cannot publish transaction marker.'
                        );

                        // Hold the synthetic transaction open
                        // until the parent test process releases it.
                        if ($this->number < 3) {
                            $deadline = hrtime(true)
                                + 20_000_000_000;

                            while (true) {
                                clearstatcache(
                                    true,
                                    $this->gate
                                );

                                if (is_file($this->gate)) {
                                    break;
                                }

                                check(
                                    hrtime(true) < $deadline,
                                    'Synthetic release deadline exceeded.'
                                );

                                usleep(50_000);
                            }
                        }
                    });

                    return [
                        'received' => 0,
                        'created' => 0,
                        'updated' => 0,
                        'failed' => 0,
                    ];
                }
            }
        );

        // Runs 1 and 2 use real daemon mode.
        // Run 3 verifies a freshly started worker.
        $exit = $kernel->call('china:work', [
            '--once' => $number === 3,
        ]);

        echo $kernel->output();

        check(
            $exit === 0,
            'Worker command did not exit gracefully.'
        );

        echo "PASS: Worker $number returned exit code 0.\n";

        break;

    case 'verify':
        verifyCompletedRuns($number);

        check(
            ChinaWayBillRun::query()->count() === $number
            && ChinaWayBillRun::query()
                ->whereNotNull('active_slot')
                ->count() === 0,
            'Unexpected active or duplicate run.'
        );

        check(
            DB::table('jobs')
                ->where('queue', 'china-waybills')
                ->count() === 0,
            'Completed job remained in dedicated queue.'
        );

        check(
            DB::table('failed_jobs')->count() === 0,
            'Unexpected failed-job record.'
        );

        $probes = DB::table('hfl_graceful_probe')
            ->orderBy('run_number')
            ->get();

        check(
            $probes->count() === $number,
            'Unexpected committed transaction count.'
        );

        foreach ($probes as $index => $probe) {
            check(
                (int) $probe->run_number === $index + 1
                && $probe->marker === 'committed-once',
                'Missing or duplicate committed transaction.'
            );
        }

        for ($i = 1; $i <= $number; $i++) {
            $previousMarker =
                '/tmp/hfl-graceful-' . $i . '.ready';

            check(
                is_file($previousMarker)
                && file_get_contents($previousMarker)
                    === "entered\n",
                'Importer did not execute exactly once.'
            );
        }

        foreach ([
            'customers',
            'packages',
            'containers',
            'package_sync_logs',
        ] as $table) {
            check(
                DB::table($table)->count() === 0,
                'Unexpected logistics record.'
            );
        }

        verifyOtherQueues();

        check(
            DB::table('jobs')->count() === 3,
            'Unexpected remaining queue records.'
        );

        echo "PASS: Run $number completed and released its active slot.\n";
        echo "PASS: Synthetic transaction committed exactly once.\n";
        echo "PASS: Completed queue job removed.\n";
        echo "PASS: Other queues unchanged; no failed jobs.\n";

        break;

    default:
        throw new RuntimeException('Unknown smoke phase.');
}

Http::assertNothingSent();

echo "Phase completed: $phase/$number\n";
