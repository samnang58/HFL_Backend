<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

final class DataExportTest extends TestCase
{
    use RefreshDatabase;
    private function url(array $params = []): string
    {
        return '/api/v1/settings/data-export.xlsx?'.http_build_query($params + ['categories'=>['containers','income','expenses'],'period'=>'all','mode'=>'both']);
    }
    private function staff(string $role='Super Admin'): void
    {
        $staff = User::create(['name'=>'Synthetic Export Staff','email'=>'data-export@example.invalid','password'=>Hash::make('synthetic-only'),'role'=>$role,'is_active'=>true]);
        Sanctum::actingAs($staff);
    }
    private function workbook($response)
    {
        $file=tempnam(sys_get_temp_dir(),'hfl-test-');
        try {
            file_put_contents($file,base64_decode($response->json('data.base64'),true));
            return (new Xlsx())->load($file);
        } finally { unlink($file); }
    }
    public function test_selected_data_period_and_currency_are_correct(): void
    {
        $this->staff();
        DB::table('containers')->insert([
            ['container_number'=>'C-IN','actual_arrival'=>'2026-01-01'],
            ['container_number'=>'C-OUT','actual_arrival'=>'2025-12-31'],
            ['container_number'=>'C-NULL','actual_arrival'=>null],
        ]);
        DB::table('incomes')->insert([
            ['income_no'=>'I1','amount'=>'0.3000','received_at'=>'2026-01-01','is_test'=>false],
            ['income_no'=>'I2','amount'=>'0.6000','received_at'=>'2026-01-31','is_test'=>false],
            ['income_no'=>'I3','amount'=>'100','received_at'=>'2026-01-02','is_test'=>true],
        ]);
        DB::table('expenses')->insert([
            ['expense_no'=>'E1','amount'=>'0.1001','currency'=>'USD','status'=>'Paid','expense_date'=>'2026-01-01','description'=>'=1+1','container_id'=>1],
            ['expense_no'=>'E2','amount'=>'4000','currency'=>'KHR','status'=>'Paid','expense_date'=>'2026-01-31','description'=>null,'container_id'=>null],
            ['expense_no'=>'E3','amount'=>'5','currency'=>'USD','status'=>'Pending','expense_date'=>'2026-01-15','description'=>null,'container_id'=>null],
            ['expense_no'=>'E4','amount'=>'999','currency'=>'USD','status'=>'Cancelled','expense_date'=>'2026-01-15','description'=>null,'container_id'=>null],
            ['expense_no'=>'E5','amount'=>'999','currency'=>'USD','status'=>'Paid','expense_date'=>'2026-02-01','description'=>null,'container_id'=>null],
        ]);
        DB::table('payments')->insert(['payment_no'=>'P1','amount'=>'0.3','status'=>'Confirmed','paid_at'=>'2026-01-01','is_test'=>false]);
        $response=$this->getJson($this->url(['period'=>'custom','from'=>'2026-01-01','to'=>'2026-01-31']))->assertOk()->assertJsonPath('data.count',7);
        $book=$this->workbook($response);
        try {
            $this->assertSame(['Summary','Containers','Income','Expenses'],$book->getSheetNames());
            $rows=array_column($book->getSheet(0)->toArray(null,false,false),1,0);
            $this->assertEquals(1,$rows['Arrived containers']);
            $this->assertEquals(0.9,$rows['Recorded income (currency not recorded)']);
            $this->assertEquals(0.1001,$rows['Paid expenses (USD)']);
            $this->assertEquals(4000,$rows['Paid expenses (KHR)']);
            $this->assertEquals(5.1001,$rows['Total non-cancelled expenses (USD)']);
            $this->assertEquals(0.1001,$rows['Paid container-linked expenses (USD)']);
            $this->assertSame('=1+1',$book->getSheetByName('Expenses')->getCell('E2')->getValue());
            $this->assertSame(DataType::TYPE_STRING,$book->getSheetByName('Expenses')->getCell('E2')->getDataType());
            $this->assertDatabaseHas('audit_logs',['action'=>'DATA EXPORT','status'=>'success']);
        } finally {$book->disconnectWorksheets();}
    }
    public function test_all_categories_empty_summary_and_details(): void
    {
        $this->staff();
        $categories=['containers','shipments','packages','customers','income','expenses','invoices','payments'];
        $book=$this->workbook($this->getJson($this->url(['categories'=>$categories,'mode'=>'summary']))->assertOk()->assertJsonPath('data.count',0));
        $this->assertSame(['Summary'],$book->getSheetNames());$book->disconnectWorksheets();
        $book=$this->workbook($this->getJson($this->url(['categories'=>$categories,'mode'=>'details']))->assertOk()->assertJsonPath('data.count',0));
        $this->assertSame(['Containers','Shipments','Packages','Customers','Income','Expenses','Invoices','Payments'],$book->getSheetNames());$book->disconnectWorksheets();
    }
    public function test_customer_export_excludes_secrets_and_test_customers(): void
    {
        $this->staff();
        DB::table('customers')->insert([
            ['customer_id'=>'REAL001','phone'=>'012345678','password'=>'synthetic-password-marker'],
            ['customer_id'=>'HFLTEST001','phone'=>'000','password'=>'synthetic-password-marker'],
        ]);
        $book=$this->workbook($this->getJson($this->url(['categories'=>['customers'],'mode'=>'details']))->assertOk()->assertJsonPath('data.count',1));
        $sheet=$book->getSheet(0);
        $this->assertSame('012345678',$sheet->getCell('G2')->getValue());
        $this->assertStringNotContainsString('synthetic-password-marker',json_encode($sheet->toArray(null,false)));
        $book->disconnectWorksheets();
    }
    public function test_invalid_selection_and_dates_are_rejected(): void
    {
        $this->staff();
        foreach ([['categories'=>['users']],['categories'=>['income','income']],['period'=>'custom','from'=>'2026-02-01','to'=>'2026-01-01'],['mode'=>'bad']] as $p) {
            $this->getJson($this->url($p))->assertUnprocessable()->assertJsonMissingPath('data.base64');
        }
    }
    public function test_unauthenticated_is_denied(): void { $this->getJson($this->url())->assertUnauthorized(); }
    public function test_non_super_admin_is_denied(): void { $this->staff('Sales');$this->getJson($this->url())->assertForbidden(); }
    public function test_customer_bearer_token_is_denied_before_throttle(): void
    {
        $customer=Customer::create(['customer_id'=>'EXPORTPROBE','full_name'=>'Synthetic','status'=>'Active']);
        $response=$this->withToken($customer->createToken('data-export-probe')->plainTextToken)->getJson($this->url());
        $this->assertContains($response->status(),[401,403]);$response->assertJsonMissingPath('data.base64');
    }
    public function test_export_rate_limit(): void
    {
        $this->staff();
        for($i=0;$i<5;$i++) $this->getJson($this->url(['mode'=>'summary']))->assertOk();
        $this->getJson($this->url())->assertStatus(429)->assertHeader('Retry-After');
    }
    public function test_over_limit_rejects_without_a_partial_workbook(): void
    {
        $this->staff();
        for($i=0;$i<5001;$i+=100){
            $rows=[];for($j=$i;$j<min($i+100,5001);$j++) $rows[]=['container_number'=>'LIMIT-'.$j];
            DB::table('containers')->insert($rows);
        }
        $this->getJson($this->url(['categories'=>['containers'],'mode'=>'summary']))->assertUnprocessable()->assertJsonMissingPath('data.base64');
    }
}
