<?php
namespace App\Console\Commands;

use App\Support\HflExchange;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Crypt,DB};

final class HflInboxWork extends Command
{
    protected $signature='hfl:inbox-work {--after=0} {--limit=25} {--repair-media} {--retry-held} {--apply}';
    protected $description='Preview an inbox batch, apply eligible waybills or restore missing image jobs';

    public function handle(): int
    {
        $media=(bool)$this->option('repair-media');
        $apply=(bool)$this->option('apply');
        if (!HflExchange::allowed() || !ctype_digit((string)$this->option('after'))
            || !ctype_digit((string)$this->option('limit'))) return 1;
        if ($media && config('hfl_media.enabled')!==true) return 1;
        if (!$media && (config('hfl_exchange.review')!==true || config('hfl_erpnext_auto.china_sync_enabled')
            || ($apply && config('hfl_exchange.auto')!==true))) return 1;

        $rows=DB::table('hfl_china_inbox')->where('id','>',(int)$this->option('after'));
        if (!$media) $rows->where('state','pending_review');
        else $rows->whereIn('state',['pending_review','applied'])->when($this->option('retry-held'),fn($q)=>$q->where('media_review',true),fn($q)=>$q->whereNull('media_checked_at'));
        $last=(int)$this->option('after');
        $done=$held=0;
        foreach ($rows->orderBy('id')->limit(max(1,min(100,(int)$this->option('limit'))))->get(['event_id','id']) as $row) {
            $last=$row->id;
            try {
                if ($media) {
                    $done+=DB::transaction(fn()=>$this->repair($row->id,$apply));
                    continue;
                }
                $args=['event'=>$row->event_id,'--approve'=>$apply,'--automatic'=>$apply,
                    '--create'=>$apply && config('hfl_exchange.auto_create')===true];
                if ($this->callSilent('hfl:waybill-review',$args)===0) { $done++; continue; }
            } catch (\Throwable) {
                // Never print partner payloads or encrypted URLs.
            }
            $held++;
            if ($apply) {
                $q=DB::table('hfl_china_inbox')->where('id',$row->id);
                if ($media) $q->whereNull('media_checked_at')->update(['media_checked_at'=>now(),'media_review'=>true]);
                else $q->where('state','pending_review')->update(['state'=>'needs_review','updated_at'=>now()]);
            }
        }
        $this->line(($apply?'Applied':'Preview')." count=$done held=$held last_id=$last");
        return $held ? 1 : 0;
    }

    private function repair(int $id,bool $write): int
    {
        $r=DB::table('hfl_china_inbox')->where('id',$id)->lockForUpdate()->first();
        if (!$r || !in_array($r->state,['pending_review','applied'],true)) return 0;
        $raw=Crypt::decryptString($r->encrypted_event);
        $p=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        $customer=DB::table('customers')->where('id',$r->customer_pk)->first();
        $urls=$p['image_urls']??[];
        if (!hash_equals($r->body_hash,hash('sha256',$raw)) || $p['event_id']!==$r->event_id
            || !$customer || $customer->customer_id!==$p['customer_id'] || strtolower(trim((string)$customer->status))!=='active'
            || $p['tracking_number']!==$r->tracking_number || !is_array($urls) || !array_is_list($urls)
            || count($urls)>12) throw new \RuntimeException();
        $n=0;
        foreach ($urls as $slot=>$url) {
            $where=['event_id'=>$r->event_id,'slot'=>$slot];
            if (DB::table('hfl_china_media')->where($where)->exists()) continue;
            app(\App\Services\HflChinaMedia::class)->host($url);
            if ($write) DB::table('hfl_china_media')->insert($where+[
                'available_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            $n++;
        }
        if ($write) DB::table('hfl_china_inbox')->where('id',$id)->update(['media_checked_at'=>now(),'media_review'=>false]);
        return $n;
    }
}
