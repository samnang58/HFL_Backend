<?php

namespace Tests\Feature;

use App\Http\Controllers\ShipmentController;
use App\Models\Container;
use App\Models\Package;
use App\Models\Shipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PredeployV25ShipmentQueryTest extends TestCase
{
    use RefreshDatabase;

    private function makePackage(string $name, float $cbm, float $weight): Package
    {
        return Package::create([
            'package_id' => $name,
            'tracking_number' => $name,
            'total_cbm' => $cbm,
            'total_weight' => $weight,
        ]);
    }

    private function capture(\Closure $callback): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $callback();
            $queries = DB::getQueryLog();
            $this->assertSame(200, $response->getStatusCode());
            return [$response->getData(true)['data'], count($queries)];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_list_batches_totals_and_preserves_linked_packages(): void
    {
        $first = $this->makePackage('V25-P1', 1.125, 10.5);
        $second = $this->makePackage('V25-P2', 2.375, 20.25);
        $shipment = Shipment::create([
            'shipment_number' => 'V25-S0',
            'package_ids' => json_encode([$first->id, $first->id, 999999]),
        ]);
        $container = Container::create([
            'shipment_id' => $shipment->id,
            'container_number' => 'V25-C0',
        ]);
        $container->packages()->attach([$first->id, $second->id]);
        $controller = app(ShipmentController::class);
        [$one, $oneQueries] = $this->capture(fn () => $controller->index(Request::create('/')));
        $this->assertCount(1, $one);
        $this->assertSame(3, $one[0]['package_count']); // Summary retains missing legacy ID.
        $this->assertEquals(3.5, $one[0]['total_cbm']);
        $this->assertEquals(30.75, $one[0]['total_weight']);
        $this->assertSame(1, $one[0]['container_count']);
        $this->assertCount(2, $one[0]['containers'][0]['packages']);

        for ($i = 1; $i <= 12; $i++) {
            $s = Shipment::create([
                'shipment_number' => 'V25-S'.$i,
                'package_ids' => json_encode([$first->id]),
            ]);
            $c = Container::create([
                'shipment_id' => $s->id,
                'container_number' => 'V25-C'.$i,
            ]);
            $c->packages()->attach($second->id);
        }
        [$many, $manyQueries] = $this->capture(fn () => $controller->index(Request::create('/')));
        $this->assertCount(13, $many);
        $this->assertSame('V25-S12', $many[0]['shipment_number']);
        $this->assertEquals(3.5, $many[0]['total_cbm']);
        $this->assertEquals(30.75, $many[0]['total_weight']);
        $this->assertSame($oneQueries, $manyQueries, 'Query count must not grow per shipment.');
        $this->assertLessThanOrEqual(8, $manyQueries);
    }

    public function test_detail_batches_package_queries_and_counts_only_existing_records(): void
    {
        $ids = [];
        for ($i = 0; $i < 20; $i++) {
            $ids[] = $this->makePackage('V25-D'.$i, 0.25, 2.5)->id;
        }
        $s = Shipment::create([
            'shipment_number' => 'V25-D-S',
            'package_ids' => json_encode([$ids[0]]),
        ]);
        $controller = app(ShipmentController::class);
        [$one, $oneQueries] = $this->capture(fn () => $controller->show($s->id));
        $this->assertSame(1, $one['package_count']);
        $s->update(['package_ids' => json_encode(array_merge($ids, [$ids[0], 999999]))]);
        [$many, $manyQueries] = $this->capture(fn () => $controller->show($s->id));
        $this->assertSame(20, $many['package_count']);
        $this->assertEquals(5.0, $many['total_cbm']);
        $this->assertEquals(50.0, $many['total_weight']);
        $this->assertSame($oneQueries, $manyQueries, 'Query count must not grow per package.');
    }

    public function test_totals_across_multiple_lookup_batches(): void
    {
        $ids = [];
        for ($i = 0; $i < 251; $i++) {
            $ids[] = $this->makePackage('V25-B'.$i, 0.125, 1.5)->id;
        }
        $s = Shipment::create([
            'shipment_number' => 'V25-B-S',
            'package_ids' => json_encode($ids),
        ]);
        $controller = app(ShipmentController::class);
        [$data, $queries] = $this->capture(fn () => $controller->show($s->id));
        $this->assertSame(251, $data['package_count']);
        $this->assertEquals(31.375, $data['total_cbm']);
        $this->assertEquals(376.5, $data['total_weight']);
        $this->assertLessThanOrEqual(8, $queries);
    }
}
