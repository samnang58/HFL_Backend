<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Services\PackageDashboardMetrics;
use App\Support\BoundedPagination;
use App\Support\CanonicalDatabaseId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class QueryOptimizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_aggregation_matches_original_queries(): void
    {
        DB::table('customers')->insert([['customer_id' => 'QUERY-PROBE']]);
        foreach ([
            'IN_TRANSIT','ARRIVED_CAMBODIA','RECEIVED_CAMBODIA',
            'Ready for Billing','Ready for Delivery','Delivered',
            'RECEIVED_CHINA','LOADING','UNKNOWN',null,
        ] as $i => $status) {
            DB::table('packages')->insert([
                'package_id'=>'PROBE-'.$i,
                'customer_id'=>'QUERY-PROBE',
                'pricing_type'=>'GC',
                'status'=>$status,
                'total_cbm'=>1.25,
                'total_weight'=>2.5,
            ]);
        }

        $query = Package::where('customer_id','QUERY-PROBE');

        $m = PackageDashboardMetrics::calculate($query);

        $this->assertSame((clone $query)->count(),(int)$m->packages);

        $this->assertEquals(
            (clone $query)->sum('total_cbm'),$m->total_cbm
        );

        $this->assertEquals(
            (clone $query)->sum('total_weight'),$m->total_weight
        );

        foreach ([
            'in_transit'=>['IN_TRANSIT'],
            'waiting_receive'=>['ARRIVED_CAMBODIA'],
            'arrived_cambodia'=>['RECEIVED_CAMBODIA'],
            'ready_billing'=>['Ready for Billing'],
            'ready_delivery'=>['Ready for Delivery'],
            'delivered'=>['Delivered'],
            'china_warehouse'=>['RECEIVED_CHINA','LOADING'],
        ] as $alias=>$statuses) {
            $this->assertSame(
                (clone $query)->whereIn('status',$statuses)->count(),
                (int)$m->$alias
            );
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        PackageDashboardMetrics::calculate($query);

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1,$count);

        $empty = PackageDashboardMetrics::calculate(
            Package::where('customer_id','NOT-PRESENT')
        );

        $this->assertSame(0,(int)$empty->packages);
        $this->assertEquals(0,$empty->total_cbm);
    }

    public function test_pagination_accepts_valid_values(): void
    {
        $this->assertSame(
            25,BoundedPagination::perPage(Request::create('/'),25)
        );

        $this->assertSame(
            100,BoundedPagination::perPage(
                Request::create('/?per_page=100&page=2'),25
            )
        );
    }

    public function test_pagination_rejects_excessive_or_invalid_values(): void
    {
        foreach ([
            'per_page=0','per_page=-1','per_page=1001',
            'per_page=abc','per_page[]=1','page=0',
            'page=100001',
        ] as $input) {
            try {
                BoundedPagination::perPage(
                    Request::create('/?'.$input),25
                );
                $this->fail('Invalid pagination accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_noncanonical_finance_identifiers_are_rejected(): void
    {
        $this->assertSame('1234',CanonicalDatabaseId::normalize(1234));
        $this->assertSame('1234',CanonicalDatabaseId::normalize('1234'));

        foreach ([
            '0001234','1234x','1234 ','1e3','1.5',
            '0','-1',null,true,1234.0,[],
            '999999999999999999999999999',
        ] as $id) {
            $this->assertNull(CanonicalDatabaseId::normalize($id));
        }
    }
}
