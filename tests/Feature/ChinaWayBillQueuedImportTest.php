<?php

namespace Tests\Feature;

use App\Models\ChinaWayBillRun;
use App\Models\Package;
use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillQueuedImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL =
        'https://waybill.example.test/synthetic/query';

    private const IMPORT_TABLES = [
        'customers',
        'packages',
        'containers',
        'tracking_events',
        'container_tracking_events',
        'container_packages',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Explicit opt-in for isolated submission tests.
        config([
            'china_waybill.background_submission_enabled' => true,
        ]);

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' =>
                'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' =>
                'synthetic-queued-import-token',
            'china_waybill.max_attempts' => 1,
            'china_waybill.page_size' => 20,
            'china_waybill.max_pages' => 2,
            'hfl_erpnext_auto.china_sync_enabled' => true,
        ]);
    }

    private function validSyntheticRow(): array
    {
        return [
            'Number' => 'SYNTHETIC-QUEUED-001',
            'CustomerNumber' => 'HFL99007',
            'CustomerName' => 'Synthetic Customer',
            'InsideNO' => 'SYNTHETIC-QUEUED-CONT',
            'GoodsName' => 'Synthetic Product',
            'quantity' => 1,
            'CustomerVolume' => 0.25,
            'ExpressQTY' => 1,
            'shipping_mode' => 'LAND',
            'pricing_type' => 'GC',
            'from_warehouse' => 'China Warehouse',
            'to_warehouse' => 'Cambodia',
            'boxes' => [
                [
                    'length' => 100,
                    'width' => 50,
                    'height' => 50,
                    'unit' => 'cm',
                    'quantity' => 1,
                    'weight' => 10,
                ],
            ],
        ];
    }

    private function fakeProviderRows(array $rows): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => count($rows),
                'data' => $rows,
            ]),
        ]);
    }

    private function submitRun(): ChinaWayBillRun
    {
        $run = app(ChinaWayBillSubmissionService::class)
            ->submit([], 'cli');

        $this->assertInstanceOf(
            ChinaWayBillRun::class,
            $run
        );

        $this->assertSame('queued', $run->status);
        $this->assertSame('waybill', $run->active_slot);

        $this->assertDatabaseCount('jobs', 1);

        return $run;
    }

    private function executeQueuedJob(): void
    {
        $job = Queue::connection('china-waybills')
            ->pop('china-waybills');

        $this->assertNotNull($job);

        // Execute the actual serialized job using the
        // registered production importer implementation.
        // No persistent worker or external network is used.
        $job->fire();
    }

    private function assertImportCounts(int $expected): void
    {
        foreach (self::IMPORT_TABLES as $table) {
            $this->assertDatabaseCount($table, $expected);
        }
    }

    public function test_actual_queued_import_completes_and_releases_slot(): void
    {
        $this->fakeProviderRows([
            $this->validSyntheticRow(),
        ]);

        $run = $this->submitRun();

        // Submission must not execute the import inline.
        $this->assertImportCounts(0);

        Http::assertNothingSent();

        $this->executeQueuedJob();

        $stored = $run->fresh();

        $this->assertSame('completed', $stored->status);
        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->failure_code);
        $this->assertNotNull($stored->started_at);
        $this->assertNotNull($stored->finished_at);

        $expected = [
            'received' => 1,
            'created' => 1,
            'updated' => 0,
            'failed' => 0,
            'duplicates' => 0,
            'containers_created' => 1,
            'packages_attached' => 1,
            'pages' => 1,
            'reported_count' => 1,
        ];

        $this->assertCount(
            count($expected),
            $stored->result
        );

        foreach ($expected as $key => $value) {
            $this->assertSame(
                $value,
                $stored->result[$key]
            );
        }

        foreach (['mode', 'errors', 'synced_at'] as $field) {
            $this->assertArrayNotHasKey(
                $field,
                $stored->result
            );
        }

        $this->assertImportCounts(1);

        $package = Package::query()->firstOrFail();

        $this->assertSame(
            'SYNTHETIC-QUEUED-001',
            $package->china_waybill_number
        );

        $this->assertNull($package->tracking_number);
        $this->assertSame('GC', $package->pricing_type);

        $this->assertDatabaseCount('jobs', 0);

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'success',
            'created_count' => 1,
            'failed_count' => 0,
        ]);

        Http::assertSentCount(1);
    }

    public function test_mixed_rows_produce_partial_run(): void
    {
        $this->fakeProviderRows([
            $this->validSyntheticRow(),
            [
                'GoodsName' => 'Synthetic Invalid Row',
            ],
        ]);

        $run = $this->submitRun();

        $this->executeQueuedJob();

        $stored = $run->fresh();

        $this->assertSame('partial', $stored->status);
        $this->assertSame(2, $stored->result['received']);
        $this->assertSame(1, $stored->result['created']);
        $this->assertSame(0, $stored->result['updated']);
        $this->assertSame(1, $stored->result['failed']);
        $this->assertNull($stored->active_slot);

        $this->assertArrayNotHasKey(
            'errors',
            $stored->result
        );

        $this->assertImportCounts(1);
        $this->assertDatabaseCount('jobs', 0);

        $this->assertDatabaseHas('package_sync_logs', [
            'status' => 'partial',
            'created_count' => 1,
            'failed_count' => 1,
        ]);

        Http::assertSentCount(1);
    }

    public function test_all_invalid_rows_produce_failed_run(): void
    {
        $this->fakeProviderRows([
            [
                'GoodsName' => 'Synthetic Invalid Row',
            ],
        ]);

        $run = $this->submitRun();

        $this->executeQueuedJob();

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame(
            'all_rows_failed',
            $stored->failure_code
        );

        $this->assertSame(1, $stored->result['received']);
        $this->assertSame(0, $stored->result['created']);
        $this->assertSame(1, $stored->result['failed']);

        $this->assertNull($stored->active_slot);

        $this->assertImportCounts(0);
        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(1);
    }

    public function test_empty_provider_result_completes_without_import(): void
    {
        $this->fakeProviderRows([]);

        $run = $this->submitRun();

        $this->executeQueuedJob();

        $stored = $run->fresh();

        $this->assertSame('completed', $stored->status);
        $this->assertSame(0, $stored->result['received']);
        $this->assertSame(0, $stored->result['created']);
        $this->assertSame(0, $stored->result['updated']);
        $this->assertSame(0, $stored->result['failed']);
        $this->assertNull($stored->active_slot);

        $this->assertImportCounts(0);
        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(1);
    }

    public function test_disabled_integration_blocks_queued_import(): void
    {
        Http::fake();

        $run = $this->submitRun();

        config([
            'hfl_erpnext_auto.china_sync_enabled' => false,
        ]);

        $this->executeQueuedJob();

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame(
            'integration_disabled',
            $stored->failure_code
        );

        $this->assertNull($stored->result);
        $this->assertNull($stored->active_slot);

        $this->assertImportCounts(0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('package_sync_logs', 0);

        Http::assertNothingSent();
    }

    public function test_queued_upstream_failure_is_sanitized(): void
    {
        Http::fake([
            self::URL => Http::response([
                'message' =>
                    'synthetic-sensitive-provider-error',
            ], 503),
        ]);

        $run = $this->submitRun();

        try {
            $this->executeQueuedJob();

            $this->fail('Expected queued import failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'China synchronization execution failed.',
                $exception->getMessage()
            );

            $this->assertNull(
                $exception->getPrevious()
            );
        }

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame(
            'import_failed',
            $stored->failure_code
        );

        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->result);

        $this->assertImportCounts(0);

        $this->assertDatabaseHas('package_sync_logs', [
            'status' => 'failed',
            'message' => 'China API synchronization failed.',
        ]);

        $this->assertStringNotContainsString(
            'synthetic-sensitive-provider-error',
            $stored->toJson()
        );

        $this->assertStringNotContainsString(
            'synthetic-sensitive-provider-error',
            json_encode(
                DB::table('package_sync_logs')->get(),
                JSON_THROW_ON_ERROR
            )
        );

        Http::assertSentCount(1);
    }

    public function test_progress_is_persisted_before_import_transaction(): void
    {
        $run = $this->submitRun();

        $fetchObserved = false;
        $importObserved = false;

        Http::fake([
            self::URL => function () use (
                $run,
                &$fetchObserved
            ) {
                $stored = $run->fresh();

                $this->assertSame('running', $stored->status);
                $this->assertSame('fetching', $stored->progress_stage);
                $this->assertNull($stored->fetched_rows);
                $this->assertNull($stored->result);

                $this->assertImportCounts(0);

                $fetchObserved = true;

                return Http::response([
                    'code' => 0,
                    'count' => 1,
                    'data' => [$this->validSyntheticRow()],
                ]);
            },
        ]);

        \Illuminate\Support\Facades\Event::listen(
            'eloquent.creating: ' . Package::class,
            function (Package $package) use (
                $run,
                &$importObserved
            ): void {
                $stored = $run->fresh();

                $this->assertSame('running', $stored->status);
                $this->assertSame('importing', $stored->progress_stage);
                $this->assertSame(1, (int) $stored->fetched_rows);
                $this->assertSame(1, (int) $stored->fetched_pages);
                $this->assertNull($stored->result);

                $importObserved = true;
            }
        );

        $this->executeQueuedJob();

        $this->assertTrue($fetchObserved);
        $this->assertTrue($importObserved);

        $stored = $run->fresh();

        $this->assertSame('completed', $stored->status);
        $this->assertSame(1, $stored->result['created']);
        $this->assertSame(1, (int) $stored->fetched_rows);
        $this->assertNull($stored->active_slot);

        $this->assertImportCounts(1);
        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(1);
    }

    public function test_all_failed_log_and_run_have_consistent_status(): void
    {
        $this->fakeProviderRows([
            ['GoodsName' => 'Synthetic Invalid Row'],
        ]);

        $run = $this->submitRun();

        $this->executeQueuedJob();

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame('all_rows_failed', $stored->failure_code);
        $this->assertSame(1, $stored->result['failed']);
        $this->assertSame(0, $stored->result['created']);
        $this->assertSame(1, (int) $stored->fetched_rows);
        $this->assertSame(1, (int) $stored->fetched_pages);

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'failed',
            'created_count' => 0,
            'failed_count' => 1,
        ]);

        $this->assertImportCounts(0);
        $this->assertDatabaseCount('jobs', 0);

        Http::assertSentCount(1);
    }


    private function assertAtomicFinalizationFailure(
        ChinaWayBillRun $run
    ): void {
        try {
            $this->executeQueuedJob();

            $this->fail(
                'Expected atomic finalization failure.'
            );
        } catch (RuntimeException $e) {
            $this->assertSame(
                'China synchronization execution failed.',
                $e->getMessage()
            );

            $this->assertNull($e->getPrevious());
        }

        // No logistics writes from the failed transaction
        // may remain, including previously successful rows.
        $this->assertImportCounts(0);

        $stored = $run->fresh();

        $this->assertSame('failed', $stored->status);
        $this->assertSame('import_failed', $stored->failure_code);
        $this->assertNull($stored->active_slot);
        $this->assertNull($stored->result);
        $this->assertNotNull($stored->finished_at);

        // Fetch progress was persisted before the transaction.
        $this->assertSame(1, (int) $stored->fetched_rows);
        $this->assertSame(1, (int) $stored->fetched_pages);

        $this->assertDatabaseMissing('package_sync_logs', [
            'status' => 'success',
        ]);

        $this->assertDatabaseCount('package_sync_logs', 1);

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'failed',
            'message' => 'China API synchronization failed.',
        ]);

        $this->assertStringNotContainsString(
            'synthetic-atomic-failure',
            json_encode(
                DB::table('package_sync_logs')->get(),
                JSON_THROW_ON_ERROR
            )
        );

        Http::assertSentCount(1);
    }

    public function test_final_run_update_failure_rolls_back_import_and_log(): void
    {
        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->fakeProviderRows([
            $this->validSyntheticRow(),
        ]);

        $run = $this->submitRun();

        // Inject a real database failure only when the
        // completed terminal state is being written.
        DB::unprepared("
            CREATE TRIGGER synthetic_fail_run_completion
            BEFORE UPDATE OF status ON china_waybill_runs
            WHEN NEW.status = 'completed'
            BEGIN
                SELECT RAISE(ABORT, 'synthetic-atomic-failure');
            END
        ");

        try {
            $this->assertAtomicFinalizationFailure($run);
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS synthetic_fail_run_completion'
            );
        }
    }

    public function test_success_log_insert_failure_rolls_back_import(): void
    {
        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->fakeProviderRows([
            $this->validSyntheticRow(),
        ]);

        $run = $this->submitRun();

        DB::unprepared("
            CREATE TRIGGER synthetic_fail_success_log
            BEFORE INSERT ON package_sync_logs
            WHEN NEW.status = 'success'
            BEGIN
                SELECT RAISE(ABORT, 'synthetic-atomic-failure');
            END
        ");

        try {
            $this->assertAtomicFinalizationFailure($run);
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS synthetic_fail_success_log'
            );
        }
    }

}
