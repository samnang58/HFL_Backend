<?php

namespace Tests\Feature;

use App\Http\Controllers\FinanceController;
use App\Http\Controllers\ReportController;
use App\Models\Package;
use App\Support\BoundedReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ReportOptimizationTest extends TestCase
{
    use RefreshDatabase, LegacyFixture;

    public function test_report_limit_rejects_instead_of_truncating(): void
    {
        for ($i=1; $i<=4; $i++) {
            DB::table('packages')->insert([
                'package_id'=>'REPORT-PROBE-'.$i,
                'pricing_type'=>'GC',
            ]);
        }

        $this->assertCount(
            4,BoundedReport::rows(Package::query(),['id'],4)
        );

        $this->expectException(ValidationException::class);

        BoundedReport::rows(Package::query(),['id'],3);
    }

    public function test_finance_report_preserves_totals_and_isolates_invoices(): void
    {
        DB::table('customers')->insert([['customer_id' => 'REPORT-A'], ['customer_id' => 'REPORT-B']]);
        foreach ([1234=>'REPORT-A',1235=>'REPORT-B'] as $id=>$customer) {
            DB::table('invoices')->insert([
                'id'=>$id,
                'invoice_no'=>'REPORT-INV-'.$id,
                'customer_id'=>$customer,
                'grand_total'=>100,
                'paid_amount'=>30,
                'outstanding'=>70,
                'status'=>'Unpaid',
                'is_test'=>false,
            ]);
        }

        $this->deferForeignKeysForLegacyFixture();
        foreach (['1234','0001234','1235'] as $i=>$reference) {
            $payment = [
                'payment_no'=>'REPORT-PAY-'.$i,
                'receipt_no'=>'REPORT-RCP-'.$i,
                'invoice_id'=>$reference,
                'customer_id'=>'REPORT-A',
                'amount'=>10,
                'status'=>'Confirmed',
                'is_test'=>false,
            ];
            if ($reference === '0001234') {
                $this->insertLegacyPayment($payment);
            } else {
                DB::table('payments')->insert($payment);
            }
        }

        $controller=app(ReportController::class);

        $report=$controller->customerFinance(
            Request::create('/?customer_id=REPORT-A')
        )->getData(true)['data'];

        $this->assertEquals(100,$report['totals']['invoiced']);
        $this->assertEquals(30,$report['totals']['paid']);
        $this->assertCount(3,$report['payments']);

        $payments=collect($report['payments'])->keyBy('payment_no');

        $this->assertSame(
            'REPORT-INV-1234',
            $payments['REPORT-PAY-0']['invoice_no']
        );
        $this->assertNull($payments['REPORT-PAY-1']['invoice_no']);
        $this->assertNull($payments['REPORT-PAY-2']['invoice_no']);

        $all=$controller->customerFinance(
            Request::create('/')
        )->getData(true)['data'];

        $this->assertEquals(200,$all['totals']['invoiced']);
        $this->assertEquals(30,$all['totals']['paid']);
        $this->assertCount(2,$all['rows']);

        $finance=app(FinanceController::class);

        foreach ([0=>true,1=>false,2=>false] as $i=>$allowed) {
            $id=DB::table('payments')
                ->where('payment_no','REPORT-PAY-'.$i)->value('id');

            $receipt=$finance->receipt((int)$id)->getData(true)['data'];

            if ($allowed) {
                $this->assertSame(
                    1234,(int)$receipt['invoice']['id']
                );
            } else {
                $this->assertNull($receipt['invoice']);
            }
        }
    }
}
