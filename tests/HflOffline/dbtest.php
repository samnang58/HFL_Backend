<?php
use Illuminate\Support\Facades\{Artisan,Crypt,DB,Http,Schema};
use Illuminate\Http\Request;
use App\Http\Controllers\{CustomerController,PackageController};

require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
function verify($ok,$label) {
    if (!$ok) throw new RuntimeException('Failed '.$label);
    echo "PASS $label\n";
}
$driver=DB::connection()->getDriverName();
verify($app->environment('testing') && (($driver==='sqlite' && DB::connection()->getDatabaseName()===':memory:')
    || ($driver==='mysql' && DB::connection()->getDatabaseName()==='hfl_rehearsal'
    && config('database.connections.mysql.host')==='127.0.0.1' && getenv('KIT_MYSQL')==='synthetic')), 'isolated test database');
Http::preventStrayRequests();
if (($argv[1]??'')!=='restore') {
    verify(!Schema::hasTable('migrations'),'fresh schema only');
    $file='database/migrations/2026_12_16_150000_hfl_integrity.php';
    $phase='database/migrations/2026_12_16_160000_hfl_phase_one.php';
    $finance='database/migrations/2026_12_17_120000_hfl_finance_integrity.php';
    rename($finance,'finance.php');
    rename($phase,'phase.php');
    rename($file,'pending.php');
    try {
        verify(Artisan::call('migrate',['--force'=>true])===0,'baseline migrations');
    } finally {
        rename('pending.php',$file);
        rename('phase.php',$phase);
    }
    $migration=require $file;
    DB::table('customers')->insert(['id'=>101,'customer_id'=>'HFL001','customer_code'=>'HFL001','full_name'=>'Fixture']);
    DB::table('packages')->insert(['id'=>102,'customer_id'=>'UNKNOWN','tracking_number'=>'TRACK']);
    $blocked=function($contains) use($migration) {
        try { $migration->inspectData(); } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(),$contains)) { verify(true,'blocked '.$contains); return; }
            throw $e;
        }
        throw new RuntimeException('Unexpected preflight acceptance');
    };
    $blocked('packages.customer_id');
    DB::table('packages')->where('id',102)->update(['customer_id'=>'HFL001','eta'=>'2026-02-29']);
    $blocked('packages.eta');
    DB::table('packages')->where('id',102)->update(['eta'=>'2028-02-29']);
    DB::table('quotations')->insert(['id'=>103,'customer_id'=>'HFL001']);
    DB::table('invoices')->insert(['id'=>104,'customer_id'=>'HFL001','quotation_id'=>'103']);
    DB::table('payments')->insert(['id'=>105,'customer_id'=>'HFL001','invoice_id'=>'0104']);
    $blocked('payments.invoice_id');
    DB::table('payments')->where('id',105)->update(['invoice_id'=>'104']);
    $uuid=(string)Illuminate\Support\Str::uuid();
    DB::table('hfl_china_inbox')->insert(['event_id'=>$uuid,'customer_pk'=>101,'photo_package_id'=>102,
        'tracking_number'=>'TRACK','body_hash'=>str_repeat('a',64),'encrypted_event'=>Crypt::encryptString('sample')]);
    DB::table('hfl_china_media')->insert(['event_id'=>$uuid,'slot'=>0,'available_at'=>now()]);

    // Preflight on deliberately bad synthetic rows, before constraints are added.
    try {
        $financeMigration=require 'finance.php';
        $blockedFinance=function($reason) use($financeMigration) {
            try { $financeMigration->inspectData(); } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(),$reason)) { verify(true,'finance preflight rejects '.$reason); return; }
                throw $e;
            }
            throw new RuntimeException('Finance preflight accepted invalid data');
        };
        $fixture=['payment_id'=>'105','invoice_id'=>'104','customer_id'=>'HFL001','amount'=>0];
        $bad=DB::table('incomes')->insertGetId(array_replace($fixture,['payment_id'=>'999999']));
        $blockedFinance('incomes.payment_id');
        DB::table('incomes')->where('id',$bad)->update(['payment_id'=>'0105']);
        $blockedFinance('incomes.payment_id');
        DB::table('incomes')->where('id',$bad)->update(['payment_id'=>'105','invoice_id'=>'999999']);
        $blockedFinance('incomes.invoice_id');
        DB::table('incomes')->where('id',$bad)->update(['invoice_id'=>'104','customer_id'=>'MISSING']);
        $blockedFinance('incomes.customer_id');
        DB::table('incomes')->where('id',$bad)->update(['customer_id'=>'HFL001','amount'=>1]);
        $blockedFinance('payment-linked income mismatch');
        DB::table('incomes')->where('id',$bad)->update(['amount'=>0]);
        $dup=DB::table('incomes')->insertGetId($fixture);
        $blockedFinance('duplicate incomes.payment_id');
        DB::table('incomes')->whereIn('id',[$bad,$dup])->delete();
        $qt=DB::table('quotations')->insertGetId(['customer_id'=>'MISSING']);
        $blockedFinance('quotations.customer_id');
        DB::table('quotations')->where('id',$qt)->delete();
        $tg=DB::table('telegram_customer_links')->insertGetId(['customer_id'=>'MISSING','chat_id'=>'synthetic-1']);
        $blockedFinance('telegram_customer_links.customer_id');
        DB::table('telegram_customer_links')->where('id',$tg)->update(['customer_id'=>'HFL001']);
        $financeMigration->inspectData();
        verify(true,'finance preflight accepts consistent data');
    } finally {
        rename('finance.php',$finance);
    }
    verify(Artisan::call('migrate',['--force'=>true])===0,'integrity migration');
    $controller=new CustomerController;
    verify($controller->destroy(101)->status()===409,'customer delete guard');
    verify((new PackageController)->destroy(102)->status()===409,'package delete guard');
    DB::table('customers')->insert(['id'=>109,'customer_id'=>'HFL003','customer_code'=>'HFL003','full_name'=>'Fixture']);
    $r=Request::create('/customers/109','PATCH',['full_name'=>'Fixture','customer_id'=>'HFL004']);
    $controller->update($r,109);
    verify(DB::table('customers')->where('id',109)->value('customer_code')==='HFL004','unlinked public ID change');
    config(['hfl_erpnext_auto.china_sync_enabled'=>false]);
    DB::table('customers')->where('id',101)->update(['status'=>'Active']);
    $record=function($when,$number='CN-PHASE1',$box='BOX01') {
        $event=(string)Illuminate\Support\Str::uuid();
        $body=json_encode(['event_id'=>$event,'customer_id'=>'HFL001','shipping_mark'=>'HFL001',
            'tracking_number'=>$number,'container_number'=>$box,'occurred_at'=>$when,
            'status'=>'in_transit','weight_kg'=>4.5,'dimensions_cm'=>['length'=>20,'width'=>20,'height'=>20],
            'eta_kh'=>'2026-11-30']);
        DB::table('hfl_china_inbox')->insert(['event_id'=>$event,'customer_pk'=>101,
            'tracking_number'=>$number,'body_hash'=>hash('sha256',$body),'encrypted_event'=>Crypt::encryptString($body)]);
        return $event;
    };
    $event=$record('2025-01-05T12:00:00Z');
    $approve=fn($e)=>Artisan::call('hfl:waybill-review',['event'=>$e,'--approve'=>true,'--create'=>true]);
    verify($approve($event)===1,'review disabled');
    config(['hfl_exchange.review'=>true]);
    verify(Artisan::call('hfl:waybill-review',['event'=>$event])===0 && DB::table('hfl_waybill_links')->count()===0,'preview only');
    verify(Artisan::call('hfl:waybill-review',['event'=>$event,'--approve'=>true])===1,'explicit creation');
    config(['hfl_exchange.auto'=>true,'hfl_exchange.auto_create'=>true]);
    $offset=DB::table('hfl_china_inbox')->where('event_id',$event)->value('id')-1;
    verify(Artisan::call('hfl:inbox-work',['--apply'=>true,'--after'=>(string)$offset])===0
        && DB::table('hfl_china_inbox')->where('event_id',$event)->value('state')==='applied'
        && $approve($event)===0,'automatic import and idempotent replay');
    verify($approve($record('2025-01-04T12:00:00Z'))===1,'stale event refused');
    verify($approve($record('2025-01-06T12:00:00Z','CN-PHASE1','OTHER'))===1,'container conflict');
    verify($approve($record('2025-01-07T12:00:00Z'))===0,'later event updates same package');
    DB::table('packages')->insert(['customer_id'=>'HFL004','china_waybill_number'=>'CN-OTHER']);
    verify($approve($record('2025-01-07T12:00:00Z','CN-OTHER'))===1,'other customer blocked');

    $photo=$record('2025-01-08T12:00:00Z','CN-MEDIA');
    $row=DB::table('hfl_china_inbox')->where('event_id',$photo)->first();
    $data=json_decode(Crypt::decryptString($row->encrypted_event),true);
    $data['image_urls']=['https://images.example.invalid/a.jpg'];
    $body=json_encode($data);
    DB::table('hfl_china_inbox')->where('id',$row->id)->update(['body_hash'=>hash('sha256',$body),'encrypted_event'=>Crypt::encryptString($body)]);
    config(['hfl_media.enabled'=>true,'hfl_exchange.image_host'=>'images.example.invalid']);
    $repair=fn()=>Artisan::call('hfl:inbox-work',['--repair-media'=>true,'--apply'=>true,'--after'=>(string)($row->id-1)]);
    verify($repair()===0 && $repair()===0 && DB::table('hfl_china_media')->where('event_id',$photo)->count()===1,'missing media restored once');

    $day='2025-01-02 10:00:00';
    DB::table('payments')->where('id',105)->update(['amount'=>'12.5000','status'=>'Confirmed','paid_at'=>$day]);
    $account=DB::table('cash_accounts')->insertGetId(['name'=>'Test','account_type'=>'Cash','currency'=>'USD','opening_balance_date'=>'2025-01-01']);
    $cash=DB::table('cash_transactions')->insertGetId(['cash_account_id'=>$account,'transaction_type'=>'Income','currency'=>'USD','amount'=>'12.5000','transaction_at'=>$day]);
    $match=fn($currency,$write=false)=>Artisan::call('hfl:cash-review',['payment'=>'105','cash'=>(string)$cash,'--currency'=>$currency,'--link'=>$write]);
    verify($match('KHR',true)===1 && $match('USD')===0 && DB::table('cash_transactions')->where('id',$cash)->value('reference_id')===null,'currency guard and preview');
    verify($match('USD',true)===0 && $match('USD',true)===0 && DB::table('cash_transactions')->count()===1
        && DB::table('cash_transactions')->where('reference_type','Payment')->where('reference_id',105)->count()===1,'cash reconciliation without duplicate income');
    verify(Artisan::call('hfl:cash-review')===0,'reconciliation summary');

    // This synthetic payment was inserted through Query Builder above.
    // Complete its matching invoice and income before testing the normal API.
    DB::table('invoices')->where('id',104)->update(['grand_total'=>'12.5000','paid_amount'=>'12.5000','outstanding'=>0]);
    DB::table('incomes')->insert(['payment_id'=>105,'invoice_id'=>104,'customer_id'=>'HFL001',
        'amount'=>'12.5000','received_at'=>$day,'income_no'=>'SYNTHETIC-INC-1']);
    $invoice=DB::table('invoices')->insertGetId(['invoice_no'=>'SYNTHETIC-INV-2','customer_id'=>'HFL001',
        'grand_total'=>'20.0000','paid_amount'=>0,'outstanding'=>'20.0000','status'=>'Unpaid']);
    $payment=['invoice_id'=>$invoice,'amount'=>'5.1250','method'=>'Cash','idempotency_key'=>'synthetic-payment-2','paid_at'=>$day];
    $pc=new \App\Http\Controllers\PaymentController;
    $post=fn()=> $pc->store(Request::create('/payments','POST',$payment));
    verify($post()->status()===200 && $post()->status()===200,'payment transaction and idempotent retry');
    $pid=DB::table('payments')->where('idempotency_key','synthetic-payment-2')->value('id');
    verify(DB::table('incomes')->where('payment_id',$pid)->count()===1
        && \App\Support\PaymentDecimal::units(DB::table('invoices')->where('id',$invoice)->value('outstanding'))===148750,
        'one payment-linked income and exact invoice balance');
    $ic=new \App\Http\Controllers\IncomeController;
    $manual=['customer_id'=>'HFL001','amount'=>'1.2500','category'=>'Synthetic manual income','received_at'=>$day];
    $manualPost=fn($data)=>$ic->store(Request::create('/income','POST',$data));
    verify($manualPost(array_replace($manual,['customer_id'=>'MISSING']))->status()===422,'reject unknown income customer');
    verify($manualPost(array_replace($manual,['amount'=>'0.00001']))->status()===422,'reject income precision overflow');
    verify($manualPost($manual+['payment_id'=>$pid])->status()===422,'reject manual payment link');
    verify($manualPost($manual)->status()===200 && $manualPost($manual)->status()===200
        && DB::table('incomes')->whereNull('payment_id')->count()===2,'multiple independent manual incomes retain NULL payment IDs');
    verify(Artisan::call('hfl:finance-integrity')===0,'read-only finance integrity summary');
    $manualId=DB::table('incomes')->whereNull('payment_id')->value('id');
    DB::table('incomes')->where('id',$manualId)->update(['received_at'=>'2026-02-30 10:00:00']);
    verify(Artisan::call('hfl:finance-integrity')===1
        && DB::table('incomes')->where('id',$manualId)->value('received_at')==='2026-02-30 10:00:00',
        'timestamp audit detects invalid data without repair');
    DB::table('incomes')->where('id',$manualId)->update(['received_at'=>$day]);

    $job=new \App\Jobs\TelegramPackageStatusNotificationJob(102,null,'old','stale-revision','HFL001','Old');
    $job->handle(new class extends \App\Services\Telegram\TelegramPackageNotificationService {
        public function __construct(){}
        public function notifyStatusChanged(\App\Models\Package $package,?string $oldStatus,string $eventKey): void {throw new RuntimeException('stale');}
    });
    verify(true,'stale Telegram job ignored');

}
(require 'database/migrations/2026_12_16_150000_hfl_integrity.php')->inspectData();
verify(Crypt::decryptString(DB::table('hfl_china_inbox')->where('tracking_number','TRACK')->value('encrypted_event'))==='sample'
    && DB::table('hfl_china_media')->where('event_id',DB::table('hfl_china_inbox')->where('tracking_number','TRACK')->value('event_id'))->count()===1,'encrypted event and photo queue preserved');
foreach (['packages'=>['customer_id'],'payments'=>['invoice_id','customer_id'],'invoices'=>['customer_id','quotation_id'],
          'hfl_china_inbox'=>['customer_pk','photo_package_id']] as $table=>$columns) {
    foreach ($columns as $column) {
        $blocked=false;
        try { DB::table($table)->update([$column=>'999999']); }
        catch (Illuminate\Database\QueryException $e) { $blocked=($e->errorInfo[0]??'')==='23000'; }
        verify($blocked,"foreign key $table.$column");
    }
}
// Run after both initial migration and restore; test constraint enforcement on populated rows.
foreach ([
    ['incomes','payment_id'],['incomes','invoice_id'],['incomes','customer_id'],
    ['quotations','customer_id'],['telegram_customer_links','customer_id']
] as [$table,$column]) {
    $blocked=false;
    $row=DB::table($table)->whereNotNull($column)->value('id');
    verify($row!==null,"phase2 populated $table.$column");
    try { DB::table($table)->where('id',$row)->update([$column=>'999999']); }
    catch (\Illuminate\Database\QueryException $e) { $blocked=($e->errorInfo[0]??'')==='23000'; }
    verify($blocked,"phase2 foreign key $table.$column");
}
$blocked=false;
try { DB::table('incomes')->insert(['payment_id'=>105,'invoice_id'=>104,'customer_id'=>'HFL001','amount'=>'12.5000']); }
catch (\Illuminate\Database\QueryException $e) { $blocked=($e->errorInfo[0]??'')==='23000'; }
verify($blocked,'phase2 unique payment income');
verify(DB::table('incomes')->where('payment_id',105)->count()===1
    && DB::table('telegram_customer_links')->where('customer_id','HFL001')->count()===1,
    'finance and Telegram data preserved');
(require 'database/migrations/2026_12_17_120000_hfl_finance_integrity.php')->inspectData();
verify(Artisan::call('hfl:finance-integrity')===0,'phase2 audit after schema/restore');

verify(Schema::getColumnType('packages','eta')==='date' && DB::table('packages')->where('id',102)->value('eta')==='2028-02-29','date and leap day');
verify(DB::table('hfl_waybill_links')->count()===1 && DB::table('container_packages')->count()===1
    && DB::table('packages')->where('china_waybill_number','CN-PHASE1')->where('customer_id','HFL001')->where('eta','2026-11-30')->count()===1,'waybill mapping preserved');
if ($driver==='sqlite') {
    verify(DB::scalar('PRAGMA integrity_check')==='ok' && !DB::select('PRAGMA foreign_key_check'),'SQLite checks');
    $path='/tmp/rehearsal.sqlite';
    DB::statement("VACUUM INTO '$path'");
    $restored=new PDO('sqlite:'.$path);
    verify($restored->query('PRAGMA integrity_check')->fetchColumn()==='ok'
        && !$restored->query('PRAGMA foreign_key_check')->fetchAll()
        && Crypt::decryptString($restored->query('SELECT encrypted_event FROM hfl_china_inbox ORDER BY id LIMIT 1')->fetchColumn())==='sample',
        'SQLite backup reopened');
}
echo "HFL DATABASE PASS\n";
