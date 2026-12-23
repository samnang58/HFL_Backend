<?php

namespace Tests\Feature;

use App\Http\Controllers\PackageController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PackageDetailIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_unclassified_pricing_preserves_null_and_default(): void
    {
        $id = DB::table('packages')->insertGetId([
            'package_id' => 'PRICING-NULL',
            'pricing_type' => null,
        ]);

        $this->assertNull(
            DB::table('packages')->where('id', $id)->value('pricing_type')
        );

        $id = DB::table('packages')->insertGetId([
            'package_id' => 'PRICING-DEFAULT',
        ]);

        $this->assertSame(
            'GC',
            DB::table('packages')->where('id', $id)->value('pricing_type')
        );
    }

    public function test_package_detail_isolates_financial_records(): void
    {
        DB::table('customers')->insert([['customer_id' => 'PROBE-A'], ['customer_id' => 'PROBE-B']]);
        $package = DB::table('packages')->insertGetId([
            'package_id' => 'PACKAGE-DETAIL-PROBE',
            'customer_id' => 'PROBE-A',
            'pricing_type' => null,
        ]);

        $shipment = DB::table('shipments')->insertGetId([
            'shipment_number' => 'PROBE-SHIPMENT',
            'package_ids' => json_encode([(string) $package]),
        ]);

        DB::table('shipments')->insert([
            'shipment_number' => 'PROBE-ALIAS',
            'package_ids' => json_encode(['000'.$package]),
        ]);

        foreach ([
            ['PROBE-A',false,(string)$package],
            ['PROBE-B',false,(string)$package],
            ['PROBE-A',true,(string)$package],
            ['PROBE-A',false,'000'.$package],
        ] as $i => [$customer,$isTest,$reference]) {
            $invoice = DB::table('invoices')->insertGetId([
                'invoice_no' => 'DETAIL-INV-'.$i,
                'customer_id' => $customer,
                'items' => json_encode([['package_id'=>$reference]]),
                'is_test' => $isTest,
            ]);

            DB::table('payments')->insert([
                'payment_no' => 'DETAIL-PAY-'.$i,
                'receipt_no' => 'DETAIL-RCP-'.$i,
                'invoice_id' => (string)$invoice,
                'customer_id' => $customer,
                'is_test' => $isTest,
                'amount' => 10,
            ]);

            if ($i === 0) {
                DB::table('payments')->insert([
                    'payment_no' => 'DETAIL-CROSS-CUSTOMER',
                    'receipt_no' => 'DETAIL-CROSS-RCP',
                    'invoice_id' => (string)$invoice,
                    'customer_id' => 'PROBE-B',
                    'is_test' => false,
                    'amount' => 10,
                ]);
            }
        }

        $data = app(PackageController::class)
            ->show($package)->getData(true)['data'];

        $this->assertCount(1,$data['shipments']);
        $this->assertSame($shipment,$data['shipments'][0]['id']);
        $this->assertCount(1,$data['invoices']);
        $this->assertSame('DETAIL-INV-0',$data['invoices'][0]['invoice_no']);
        $this->assertCount(1,$data['payments']);
        $this->assertSame('DETAIL-PAY-0',$data['payments'][0]['payment_no']);
    }
}
