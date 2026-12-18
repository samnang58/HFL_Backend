<?php
namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\ChinaCustomerSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Http};

final class HflChinaPush extends Command
{
    protected $signature='hfl:push-customer {code} {--send} {--initial} {--retry-reviewed}';
    protected $description='Preview one pending customer code. Explicit send only.';
    public function handle(ChinaCustomerSyncService $service): int
    {
        $code=(string)$this->argument('code');
        if (!\App\Support\HflExchange::allowed() || !preg_match('/^[A-Z0-9]{3,20}$/D',$code)) return 1;
        $row=DB::table('customer_sync_logs')->where('customer_id',$code)->where('status','pending')->first();
        $customer=Customer::where('customer_id',$code)->first();
        if (!$row || !$customer || $customer->customer_id!==$code || $row->customer_id!==$code) return 1;
        if ($this->option('initial') && ((int)$row->attempts!==0 || $row->last_error!==null)) return 1;
        try { $v=$service->buildPayload($customer); }
        catch (\InvalidArgumentException) { return 1; }
        $payload=['customer_id'=>$code,'shipping_mark'=>$v['customer_code'],'status'=>$v['status']];
        if (!$this->option('send')) {
            $this->line(json_encode($payload));
            return 0;
        }
        $cfg=config('china_customer_sync');
        $base=rtrim((string)$cfg['base_url'],'/');
        $path=(string)$cfg['endpoint'];
        $token=(string)$cfg['token'];
        if (!$service->enabled() || config('hfl_exchange.push')!==true
            || !preg_match('~^https://[a-z0-9.-]+[.][a-z]{2,}$~D',$base)
            || !preg_match('~^/[a-zA-Z0-9_/-]+$~D',$path) || str_contains($path,'//')
            || strlen($token)<32 || $token===config('hfl_exchange.secret')) return 1;
        $hash=hash('sha256',json_encode([$customer->id,$base,$path,$payload],JSON_THROW_ON_ERROR));
        if ($row->attempts>0 && (!$this->option('retry-reviewed') || !$row->last_error
            || !$row->delivery_key || $row->delivery_hash!==$hash)) {
            $this->error('Reconcile prior attempt and payload before retry.');
            return 1;
        }
        $key=$row->delivery_key ?? bin2hex(random_bytes(32));
        if ($row->delivery_hash!==null && $row->delivery_hash!==$hash) return 1;
        $query=fn()=>DB::table('customer_sync_logs')->where('id',$row->id)
            ->where('customer_id',$code)->where('updated_at',$row->updated_at)
            ->where('status','pending')->where('attempts',$row->attempts)
            ->where('delivery_key',$row->delivery_key)->where('last_error',$row->last_error);
        if ($query()->update(['attempts'=>DB::raw('attempts+1'),'last_attempt_at'=>now(),
            'delivery_key'=>$key,'delivery_hash'=>$hash,'last_error'=>null])!==1) return 1;
        $row->attempts++;
        $row->delivery_key=$key;
        $row->last_error=null;
        try {
            $response=Http::acceptJson()->asJson()->withToken($token)
                ->withHeaders(['Idempotency-Key'=>$key])->withoutRedirecting()
                ->connectTimeout(5)->timeout(15)->post($base.$path,$payload);
            $ok=$response->ok() && $response->json('accepted')===true
                && $response->json('customer_id')===$code && $response->json('idempotency_key')===$key;
        } catch (\Illuminate\Http\Client\ConnectionException) { $ok=false; }
        if (!$ok) {
            $query()->update(['last_error'=>'No verified acknowledgement']);
            $this->error('No verified acknowledgement. Review before retry.');
            return 1;
        }
        return $query()->update(['status'=>'synced','synced_at'=>now(),'last_error'=>null])===1 ? 0 : 1;
    }
}
