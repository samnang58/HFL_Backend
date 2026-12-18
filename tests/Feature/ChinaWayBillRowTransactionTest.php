<?php

namespace Tests\Feature;

use App\Models\Container;
use App\Models\ContainerTrackingEvent;
use App\Models\Customer;
use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChinaWayBillRowTransactionTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC = '/api/v1/packages/sync-china';

    private const URL =
        'https://waybill.example.test/synthetic/query';

    private const FAILED_CONTAINER = 'SYNTHETIC-FAIL-CONT';

    private const FAILURE =
        'synthetic-sensitive-row-failure';

    private const IMPORT_TABLES = [
        'packages',
        'customers',
        'containers',
        'tracking_events',
        'container_tracking_events',
        'container_packages',
    ];

    private int $lateFailures = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'china_waybill.mode' => 'real',
            'china_waybill.base_url' => 'https://waybill.example.test',
            'china_waybill.endpoint' => '/synthetic/query',
            'china_waybill.token' => 'synthetic-row-test-token',
            'china_waybill.max_attempts' => 1,
            'china_waybill.page_size' => 20,
            'china_waybill.max_pages' => 2,
            'hfl_erpnext_auto.china_sync_enabled' => true,
            'china_waybill.background_submission_enabled' => true,
        ]);

        $staff = User::create([
            'name' => 'Synthetic Row Test Admin',
            'email' => 'waybill-row-test@example.test',
            'password' => Hash::make('Synthetic-Test-Password'),
            'role' => 'Super Admin',
            'permissions' => [],
            'is_active' => true,
        ]);

        $this->withToken(
            $staff->createToken('synthetic-test')->plainTextToken
        );

        Event::listen(
            'eloquent.creating: ' . ContainerTrackingEvent::class,
            function (ContainerTrackingEvent $event): void {
                $number = Container::query()
                    ->whereKey($event->container_id)
                    ->value('container_number');

                if ($number === self::FAILED_CONTAINER) {
                    $this->lateFailures++;

                    throw new RuntimeException(self::FAILURE);
                }
            }
        );
    }

    private function makeProviderRow(
        string $tracking,
        string $customer,
        string $container
    ): array {
        // Mapping-aligned synthetic fixture.
        // Do not change production pricing defaults.
        return [
            'Number' => $tracking,
            'CustomerNumber' => $customer,
            'CustomerName' => 'Synthetic Customer',
            'InsideNO' => $container,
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

    private function providerResponse(array $rows): array
    {
        return [
            'code' => 0,
            'count' => count($rows),
            'data' => $rows,
        ];
    }

    private function submitAndExecuteRun()
    {
        $requestsBefore = Http::recorded()->count();

        $accepted = $this->postJson(self::SYNC, [])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'queued');

        $this->assertSame(
            $requestsBefore,
            Http::recorded()->count()
        );

        $job = \Illuminate\Support\Facades\Queue::connection(
            'china-waybills'
        )->pop('china-waybills');

        $this->assertNotNull($job);

        $job->fire();

        $this->assertDatabaseCount('jobs', 0);

        return $this->getJson(
            '/api/v1/china-sync/runs/' .
            $accepted->json('data.id')
        );
    }

    private function assertImportTableCounts(int $expected): void
    {
        foreach (self::IMPORT_TABLES as $table) {
            $this->assertDatabaseCount($table, $expected);
        }
    }

    private function snapshotImportTables(): array
    {
        $snapshot = [];

        foreach (self::IMPORT_TABLES as $table) {
            $snapshot[$table] = DB::table($table)
                ->get()
                ->map(static fn ($row) => (array) $row)
                ->all();
        }

        return $snapshot;
    }

    public function test_early_package_failure_rolls_back_created_customer(): void
    {
        $failureReached = 0;
        $customerExistedBeforeFailure = false;

        Event::listen(
            'eloquent.creating: ' . Package::class,
            function (Package $package) use (
                &$failureReached,
                &$customerExistedBeforeFailure
            ): void {
                if (
                    $package->china_waybill_number !==
                    'SYNTHETIC-EARLY-001'
                ) {
                    return;
                }

                $failureReached++;

                $customerExistedBeforeFailure =
                    Customer::query()
                        ->where('customer_id', 'HFL99005')
                        ->exists();

                throw new RuntimeException(self::FAILURE);
            }
        );

        Http::fake([
            self::URL => Http::response(
                $this->providerResponse([
                    $this->makeProviderRow(
                        'SYNTHETIC-EARLY-001',
                        'HFL99005',
                        'SYNTHETIC-EARLY-CONT'
                    ),
                ])
            ),
        ]);

        $response = $this->submitAndExecuteRun()
            ->assertOk()
            ->assertJsonPath('data.result.received', 1)
            ->assertJsonPath('data.result.created', 0)
            ->assertJsonPath('data.result.updated', 0)
            ->assertJsonPath('data.result.failed', 1)
            ->assertJsonPath('data.result.containers_created', 0)
            ->assertJsonPath('data.result.packages_attached', 0);

        // Prove that the customer really existed inside
        // the transaction before the package insert failed.
        $this->assertSame(1, $failureReached);
        $this->assertTrue($customerExistedBeforeFailure);

        $this->assertImportTableCounts(0);

        $this->assertStringNotContainsString(
            self::FAILURE,
            $response->getContent()
        );

        Http::assertSentCount(1);
    }

    public function test_late_new_row_failure_rolls_back_records_and_counters(): void
    {
        Http::fake([
            self::URL => Http::response(
                $this->providerResponse([
                    $this->makeProviderRow(
                        'SYNTHETIC-GOOD-001',
                        'HFL99001',
                        'SYNTHETIC-GOOD-CONT'
                    ),
                    $this->makeProviderRow(
                        'SYNTHETIC-FAIL-001',
                        'HFL99002',
                        self::FAILED_CONTAINER
                    ),
                ])
            ),
        ]);

        $response = $this->submitAndExecuteRun()
            ->assertOk()
            ->assertJsonPath('data.result.received', 2)
            ->assertJsonPath('data.result.created', 1)
            ->assertJsonPath('data.result.updated', 0)
            ->assertJsonPath('data.result.duplicates', 0)
            ->assertJsonPath('data.result.failed', 1)
            ->assertJsonPath('data.result.containers_created', 1)
            ->assertJsonPath('data.result.packages_attached', 1)
            ->assertJsonMissingPath('data.result.errors');

        $this->assertSame(
            ['China package row could not be imported.'],
            \App\Models\PackageSyncLog::query()
                ->latest('id')->firstOrFail()->errors
        );

        // Prove that the late failure was actually reached.
        $this->assertSame(1, $this->lateFailures);

        $this->assertImportTableCounts(1);

        $this->assertDatabaseHas('packages', [
            'china_waybill_number' => 'SYNTHETIC-GOOD-001',
            'pricing_type' => 'GC',
        ]);

        $this->assertDatabaseMissing('packages', [
            'china_waybill_number' => 'SYNTHETIC-FAIL-001',
        ]);

        $this->assertDatabaseMissing('customers', [
            'customer_id' => 'HFL99002',
        ]);

        $this->assertDatabaseMissing('containers', [
            'container_number' => self::FAILED_CONTAINER,
        ]);

        $this->assertDatabaseHas('package_sync_logs', [
            'source' => 'china_api',
            'status' => 'partial',
            'received' => 2,
            'created_count' => 1,
            'updated_count' => 0,
            'failed_count' => 1,
            'containers_created' => 1,
            'packages_attached' => 1,
        ]);

        $this->assertStringNotContainsString(
            self::FAILURE,
            $response->getContent()
        );

        $this->assertStringNotContainsString(
            self::FAILURE,
            json_encode(
                DB::table('package_sync_logs')->get(),
                JSON_THROW_ON_ERROR
            )
        );

        Http::assertSentCount(1);
    }

    public function test_late_update_failure_preserves_all_existing_import_records(): void
    {
        $first = $this->makeProviderRow(
            'SYNTHETIC-UPDATE-001',
            'HFL99003',
            'SYNTHETIC-ORIGINAL-CONT'
        );

        $second = $this->makeProviderRow(
            'SYNTHETIC-UPDATE-001',
            'HFL99004',
            self::FAILED_CONTAINER
        );

        $second['GoodsName'] = 'Synthetic Updated Product';
        $second['boxes'][0]['weight'] = 30;

        Http::fake([
            self::URL => Http::sequence()
                ->push($this->providerResponse([$first]))
                ->push($this->providerResponse([$second])),
        ]);

        $this->submitAndExecuteRun()
            ->assertOk()
            ->assertJsonPath('data.result.created', 1)
            ->assertJsonPath('data.result.failed', 0);

        $this->assertImportTableCounts(1);

        $before = $this->snapshotImportTables();

        $response = $this->submitAndExecuteRun()
            ->assertOk()
            ->assertJsonPath('data.result.received', 1)
            ->assertJsonPath('data.result.created', 0)
            ->assertJsonPath('data.result.updated', 0)
            ->assertJsonPath('data.result.duplicates', 0)
            ->assertJsonPath('data.result.failed', 1)
            ->assertJsonPath('data.result.containers_created', 0)
            ->assertJsonPath('data.result.packages_attached', 0);

        $this->assertSame(1, $this->lateFailures);

        // Verify the original records across all six tables,
        // rather than checking only the package record.
        $this->assertSame(
            $before,
            $this->snapshotImportTables()
        );

        $this->assertImportTableCounts(1);

        $this->assertDatabaseMissing('customers', [
            'customer_id' => 'HFL99004',
        ]);

        $this->assertDatabaseMissing('containers', [
            'container_number' => self::FAILED_CONTAINER,
        ]);

        $this->assertStringNotContainsString(
            self::FAILURE,
            $response->getContent()
        );

        Http::assertSentCount(2);
    }
}
