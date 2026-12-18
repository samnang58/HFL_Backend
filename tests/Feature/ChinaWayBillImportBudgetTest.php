<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Services\ChinaWayBillImportBudget;
use App\Services\ChinaWayBillPackageImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillImportBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const URL =
        'https://waybill.example.test/synthetic/query';

    private int $clockNanoseconds = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' =>
                'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => 'synthetic-budget-token',
            'china_waybill.max_attempts' => 1,
            'china_waybill.page_size' => 200,
            'china_waybill.max_pages' => 500,
            'hfl_erpnext_auto.china_sync_enabled' => true,
        ]);

        $this->app->instance(
            ChinaWayBillImportBudget::class,
            new ChinaWayBillImportBudget(
                fn (): int => $this->clockNanoseconds
            )
        );
    }

    private function advanceClock(int $seconds): void
    {
        $this->clockNanoseconds += $seconds * 1_000_000_000;
    }

    private function syntheticRow(): array
    {
        return [
            'Number' => 'SYNTHETIC-BUDGET-001',
            'CustomerNumber' => 'HFL99009',
            'CustomerName' => 'Synthetic Customer',
            'InsideNO' => 'SYNTHETIC-BUDGET-CONT',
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

    private function assertImportFailsWithoutWrites(): void
    {
        try {
            app(ChinaWayBillPackageImportService::class)
                ->synchronize([]);

            $this->fail('Expected bounded import failure.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'China API synchronization failed.',
                $e->getMessage()
            );

            $this->assertNull($e->getPrevious());
        }

        foreach ([
            'customers',
            'packages',
            'containers',
            'tracking_events',
            'container_tracking_events',
            'container_packages',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $this->assertDatabaseHas('package_sync_logs', [
            'status' => 'failed',
            'message' => 'China API synchronization failed.',
        ]);
    }

    public function test_budget_enforces_exact_deadline_boundaries(): void
    {
        $budget = app(ChinaWayBillImportBudget::class);

        $budget->checkRows(2000);

        try {
            $budget->checkRows(2001);
            $this->fail('Expected row-limit failure.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'China import row limit exceeded.',
                $e->getMessage()
            );
        }

        $this->advanceClock(479);

        $budget->checkFetch();
        $budget->checkImport();

        $this->advanceClock(1);

        try {
            $budget->checkFetch();
            $this->fail('Expected fetch-deadline failure.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'China import fetch deadline exceeded.',
                $e->getMessage()
            );
        }

        $this->advanceClock(239);

        $budget->checkImport();

        $this->advanceClock(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'China import execution deadline exceeded.'
        );

        $budget->checkImport();
    }

    public function test_incomplete_over_budget_pagination_imports_nothing(): void
    {
        $pages = 0;

        Http::fake([
            self::URL => function ($request) use (&$pages) {
                $pages++;

                $this->assertSame(
                    100,
                    (int) $request['limit']
                );

                $this->assertSame(
                    $pages,
                    (int) $request['page']
                );

                return Http::response([
                    'code' => 0,
                    'count' => 2001,
                    'data' => array_fill(
                        0,
                        100,
                        $this->syntheticRow()
                    ),
                ]);
            },
        ]);

        $this->assertImportFailsWithoutWrites();

        $this->assertSame(20, $pages);

        Http::assertSentCount(20);
    }

    public function test_expired_fetch_never_starts_import(): void
    {
        Http::fake([
            self::URL => function () {
                $this->advanceClock(480);

                return Http::response([
                    'code' => 0,
                    'count' => 1,
                    'data' => [$this->syntheticRow()],
                ]);
            },
        ]);

        $this->assertImportFailsWithoutWrites();

        Http::assertSentCount(1);
    }

    public function test_deadline_before_commit_rolls_back_import_batch(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => 1,
                'data' => [$this->syntheticRow()],
            ]),
        ]);

        $injected = 0;

        Event::listen(
            'eloquent.created: ' . Package::class,
            function (Package $package) use (&$injected): void {
                if (
                    $package->china_waybill_number ===
                    'SYNTHETIC-BUDGET-001'
                ) {
                    $injected++;

                    // Simulate elapsed processing time without
                    // sleeping or using a real external service.
                    $this->advanceClock(720);
                }
            }
        );

        $this->assertImportFailsWithoutWrites();

        $this->assertSame(1, $injected);

        Http::assertSentCount(1);
    }
}
