<?php

namespace Tests\Feature;

use App\Http\Controllers\PackageController;
use App\Models\Package;
use App\Services\ChinaWayBillPackageImportService;
use App\Services\ChinaWayBillRunImporter;
use App\Services\PackagePricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillImportServiceTest extends TestCase
{
    use RefreshDatabase;

    private const URL =
        'https://waybill.example.test/synthetic/query';

    private const TABLES = [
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

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' =>
                'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => 'synthetic-import-test-token',
            'china_waybill.max_attempts' => 1,
            'china_waybill.page_size' => 20,
            'china_waybill.max_pages' => 2,
            'hfl_erpnext_auto.china_sync_enabled' => true,
        ]);
    }

    private function syntheticProviderRow(): array
    {
        return [
            'Number' => 'SYNTHETIC-DIRECT-001',
            'InsideNO' => 'SYNTHETIC-DIRECT-CONT',
            'CustomerNumber' => 'HFL99006',
            'CustomerName' => 'Synthetic Customer',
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

    private function fakeProviderRow(): void
    {
        Http::fake([
            self::URL => Http::response([
                'code' => 0,
                'count' => 1,
                'data' => [$this->syntheticProviderRow()],
            ]),
        ]);
    }

    private function importService(): ChinaWayBillPackageImportService
    {
        return app(ChinaWayBillPackageImportService::class);
    }

    public function test_import_service_creates_records_without_controller(): void
    {
        $this->app->bind(
            PackageController::class,
            static function () {
                throw new LogicException(
                    'Import service must not resolve HTTP controller.'
                );
            }
        );

        $this->fakeProviderRow();

        $summary = $this->importService()->synchronize([]);

        foreach ([
            'received' => 1,
            'created' => 1,
            'updated' => 0,
            'duplicates' => 0,
            'failed' => 0,
            'containers_created' => 1,
            'packages_attached' => 1,
            'pages' => 1,
            'reported_count' => 1,
        ] as $key => $value) {
            $this->assertSame($value, $summary[$key]);
        }

        $this->assertSame('real', $summary['mode']);
        $this->assertSame([], $summary['errors']);

        foreach (self::TABLES as $table) {
            $this->assertDatabaseCount($table, 1);
        }

        $package = Package::query()->firstOrFail();

        $this->assertSame(
            'SYNTHETIC-DIRECT-001',
            $package->china_waybill_number
        );

        $this->assertNull($package->tracking_number);
        $this->assertSame('GC', $package->pricing_type);
        $this->assertSame(0.25, (float) $package->total_cbm);
        $this->assertSame(10.0, (float) $package->total_weight);

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'success',
            'created_count' => 1,
            'failed_count' => 0,
        ]);

        Http::assertSentCount(1);
    }

    public function test_repeated_import_preserves_record_counts_and_tracking(): void
    {
        $this->fakeProviderRow();

        $service = $this->importService();

        $first = $service->synchronize([]);

        $this->assertSame(1, $first['created']);

        $package = Package::query()->firstOrFail();

        DB::table('packages')
            ->where('id', $package->id)
            ->update([
                'tracking_number' => 'YC990009001',
            ]);

        $second = $service->synchronize([]);

        foreach ([
            'received' => 1,
            'created' => 0,
            'updated' => 1,
            'duplicates' => 1,
            'failed' => 0,
            'containers_created' => 0,
            'packages_attached' => 0,
        ] as $key => $value) {
            $this->assertSame($value, $second[$key]);
        }

        $this->assertSame(
            'YC990009001',
            $package->fresh()->tracking_number
        );

        foreach (self::TABLES as $table) {
            $this->assertDatabaseCount($table, 1);
        }

        $this->assertDatabaseCount('package_sync_logs', 2);

        Http::assertSentCount(2);
    }

    public function test_import_service_sanitizes_upstream_failure(): void
    {
        Http::fake([
            self::URL => Http::response(
                ['message' => 'synthetic-sensitive-error'],
                503
            ),
        ]);

        try {
            $this->importService()->synchronize([]);
            $this->fail('Expected upstream failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'China API synchronization failed.',
                $exception->getMessage()
            );

            $this->assertNull($exception->getPrevious());
        }

        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('packages', 0);
        $this->assertDatabaseCount('containers', 0);

        $this->assertDatabaseHas('package_sync_logs', [
            'status' => 'failed',
            'message' => 'China API synchronization failed.',
            'failed_count' => 1,
        ]);

        $this->assertStringNotContainsString(
            'synthetic-sensitive-error',
            json_encode(
                DB::table('package_sync_logs')->get(),
                JSON_THROW_ON_ERROR
            )
        );

        Http::assertSentCount(1);
    }

    public function test_direct_import_requires_existing_enable_flag(): void
    {
        config([
            'hfl_erpnext_auto.china_sync_enabled' => false,
        ]);

        Http::fake();

        try {
            $this->importService()->synchronize([]);
            $this->fail('Disabled integration must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'China synchronization is disabled.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('packages', 0);
        $this->assertDatabaseCount('package_sync_logs', 0);

        Http::assertNothingSent();
    }

    public function test_shared_pricing_preserves_unclassified_cargo_behavior(): void
    {
        $data = app(PackagePricingService::class)
            ->calculateAndApplyPricing([
                'shipping_mode' => 'LAND',
                'pricing_type' => null,
                'pricing_id' => 'STALE-SYNTHETIC-PRICE',
                'shipping_rate' => 999,
                'boxes' => $this->syntheticProviderRow()['boxes'],
                'delivery_fee' => 2,
            ]);

        $this->assertNull($data['pricing_type']);
        $this->assertNull($data['pricing_id']);
        $this->assertNull($data['pricing_rate_type']);
        $this->assertSame(0.0, (float) $data['shipping_rate']);
        $this->assertSame(0.0, (float) $data['shipping_cost']);
        $this->assertSame(0.25, (float) $data['total_cbm']);
        $this->assertSame(10.0, (float) $data['total_weight']);
        $this->assertSame(1, $data['box_count']);
        $this->assertSame(2.0, (float) $data['grand_total']);
    }

    public function test_background_importer_resolves_registered_adapter(): void
    {
        $this->assertInstanceOf(
            \App\Services\ChinaWayBillBackgroundImporter::class,
            $this->app->make(ChinaWayBillRunImporter::class)
        );
    }
}
