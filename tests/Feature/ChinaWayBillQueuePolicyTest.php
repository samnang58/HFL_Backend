<?php

namespace Tests\Feature;

use App\Jobs\ChinaWayBillSyncJob;
use App\Models\ChinaWayBillRun;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillQueuePolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'china_waybill.background_submission_enabled' => true,
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.mode' => 'real',
        ]);

        Http::preventStrayRequests();
        Http::fake();
    }

    private function submit(): ?ChinaWayBillRun
    {
        return app(ChinaWayBillSubmissionService::class)
            ->submit([], 'cli');
    }

    private function assertNoSubmission(): void
    {
        $this->assertDatabaseCount('china_waybill_runs', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    private function assertRejected(string $message): void
    {
        try {
            $this->submit();
            $this->fail('Invalid admission was accepted.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertNoSubmission();
    }

    public function test_direct_submission_cannot_bypass_admission(): void
    {
        foreach ([false, null, 'true', 1] as $disabled) {
            config([
                'china_waybill.background_submission_enabled' =>
                    $disabled,
            ]);

            $this->assertFalse(
                ChinaWayBillSubmissionService::admissionEnabled()
            );

            $this->assertRejected(
                'Background China synchronization is unavailable.'
            );
        }

        config([
            'china_waybill.background_submission_enabled' => true,
            'hfl_erpnext_auto.china_sync_enabled' => false,
        ]);

        $this->assertRejected(
            'Background China synchronization is unavailable.'
        );

        config([
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.mode' => 'mock',
        ]);

        $this->assertRejected(
            'Background China synchronization is unavailable.'
        );
    }

    public function test_invalid_queue_configuration_is_rejected(): void
    {
        $key = 'queue.connections.china-waybills';
        $original = config($key);

        $this->assertTrue(
            ChinaWayBillSubmissionService::queueConfigurationValid(
                $original
            )
        );

        $cases = [
            ['driver' => 'sync'],
            ['connection' => 'another-database'],
            ['table' => 'unexpected_jobs'],
            ['queue' => 'default'],
            ['queue' => 'telegram-notifications'],
            ['after_commit' => true],
            ['retry_after' => 900],
            ['retry_after' => 60],
            ['retry_after' => '960'],
        ];

        foreach ($cases as $change) {
            config([
                $key => array_replace($original, $change),
            ]);

            $this->assertRejected(
                'China synchronization queue configuration is invalid.'
            );
        }

        config([$key => $original]);
    }

    public function test_dedicated_queue_does_not_reserve_other_jobs(): void
    {
        foreach ([
            'default',
            'china-customers',
            'telegram-notifications',
        ] as $name) {
            DB::table('jobs')->insert([
                'queue' => $name,
                'payload' => '{"synthetic":true}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => now()->getTimestamp(),
                'created_at' => now()->getTimestamp(),
            ]);
        }

        $run = $this->submit();

        $this->assertInstanceOf(ChinaWayBillRun::class, $run);
        $this->assertSame('queued', $run->status);

        $this->assertDatabaseCount('china_waybill_runs', 1);
        $this->assertDatabaseCount('jobs', 4);

        // Reserve only, without executing any job handler.
        $job = Queue::connection('china-waybills')->pop();

        $this->assertNotNull($job);
        $this->assertSame('china-waybills', $job->getQueue());

        $this->assertSame(
            0,
            DB::table('jobs')
                ->where('queue', '!=', 'china-waybills')
                ->whereNotNull('reserved_at')
                ->count()
        );

        $this->assertSame(
            0,
            DB::table('jobs')
                ->where('queue', '!=', 'china-waybills')
                ->where('attempts', '!=', 0)
                ->count()
        );

        $this->assertDatabaseHas('jobs', [
            'queue' => 'china-waybills',
            'attempts' => 1,
        ]);

        $this->assertSame('queued', $run->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_real_queue_insert_failure_rolls_back_run(): void
    {
        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        // Force a genuine insert failure after the run
        // is created inside the admission transaction.
        DB::unprepared("
            CREATE TRIGGER synthetic_queue_insert_failure
            BEFORE INSERT ON jobs
            WHEN NEW.queue = 'china-waybills'
            BEGIN
                SELECT RAISE(ABORT, 'synthetic-queue-failure');
            END
        ");

        try {
            try {
                $this->submit();
                $this->fail('Expected queue insertion failure.');
            } catch (QueryException $e) {
                $this->assertStringContainsString(
                    'synthetic-queue-failure',
                    $e->getMessage()
                );
            }

            $this->assertNoSubmission();
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS synthetic_queue_insert_failure'
            );
        }

        $run = $this->submit();

        $this->assertInstanceOf(ChinaWayBillRun::class, $run);
        $this->assertDatabaseCount('china_waybill_runs', 1);
        $this->assertDatabaseCount('jobs', 1);

        Http::assertNothingSent();
    }

    public function test_timeout_and_retry_contracts_are_consistent(): void
    {
        $job = new ChinaWayBillSyncJob(
            '00000000-0000-4000-8000-000000000001'
        );

        $settings = config('queue.connections.china-waybills');

        $this->assertTrue(
            ChinaWayBillSubmissionService::queueConfigurationValid(
                $settings
            )
        );

        $this->assertSame(1, $job->tries);
        $this->assertSame(900, $job->timeout);
        $this->assertTrue($job->failOnTimeout);

        $this->assertSame(960, $settings['retry_after']);

        $this->assertSame(
            60,
            $settings['retry_after'] - $job->timeout
        );

        $this->assertNoSubmission();
    }
}
