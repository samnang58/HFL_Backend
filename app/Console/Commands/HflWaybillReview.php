<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;

final class HflWaybillReview extends Command
{
    protected $signature='hfl:waybill-review {event?} {--approve} {--create} {--automatic}';
    protected $description='List pending events or preview one. Use --approve to apply.';
    private const STAGES=['received'=>1,'loaded'=>2,'in_transit'=>3,'arrived'=>4];

    public function handle(): int
    {
        if (config('hfl_erpnext_auto.china_sync_enabled',false) || !\App\Support\HflExchange::allowed() || config('hfl_exchange.review')!==true) return 1;
        $event=$this->argument('event');
        if (!$event && !$this->option('approve')) {
            foreach (DB::table('hfl_china_inbox')->whereIn('state',['pending_review','needs_review'])->orderBy('id')->limit(50)->get(['event_id','created_at']) as $r) {
                $this->line($r->event_id.' '.$r->created_at);
            }
            return 0;
        }
        if (!Str::isUuid((string)$event)) return 1;
        try {
            return DB::transaction(fn()=>$this->review($event),3);
        } catch (\Throwable) {
            $this->error('Review failed. Check the event, customer, package, dates and container. No partial import.');
            return 1;
        }
    }

    private function review(string $event): int
    {
        $q=DB::table('hfl_china_inbox')->where('event_id',$event);
        $r=(clone $q)->lockForUpdate()->first();
        if (!$r || $r->event_id!==$event) return 1;
        if ($r->state==='applied') { $this->line('Already applied'); return 0; }
        if (!in_array($r->state,['pending_review','needs_review'],true)) return 1;
        $raw=Crypt::decryptString($r->encrypted_event);
        $p=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        $tracking=$r->tracking_number;
        $status=$p['status'];
        $time=$p['occurred_at'];
        $number=$p['container_number'] ?? null;
        $eta=$p['eta_kh'] ?? null;
        $c=DB::table('customers')->where('id',$r->customer_pk)->lockForUpdate()->first();
        if (!$c || !hash_equals($r->body_hash,hash('sha256',$raw)) || $p['event_id']!==$event
            || $tracking!==$p['tracking_number'] || !$c->customer_id || $c->customer_id!==$p['customer_id']
            || $c->customer_code!==$c->customer_id || $p['shipping_mark']!==$c->customer_id
            || strtolower(trim((string)$c->status))!=='active' || !isset(self::STAGES[$status])
            || !preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$tracking)
            || ($number!==null && !preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$number))) return 1;
        validator($p,['occurred_at'=>'required|date_format:Y-m-d\TH:i:s\Z',
            'eta_kh'=>'sometimes|date_format:Y-m-d','weight_kg'=>'sometimes|numeric|gt:0|max:100000',
            'dimensions_cm'=>'sometimes|array:length,width,height|required_array_keys:length,width,height',
            'dimensions_cm.*'=>'numeric|gt:0|max:10000'])->validate();
        $utc=substr($time,0,10).' '.substr($time,11,8);
        if ($utc>now()->utc()->addMinutes(5)->format('Y-m-d H:i:s')) return 1;
        $link=DB::table('hfl_waybill_links')->where('tracking_number',$tracking)->lockForUpdate()->first();
        if ($link && ($link->tracking_number!==$tracking || $link->occurred_utc>=$utc
            || self::STAGES[$link->partner_status]>self::STAGES[$status])) {
            $this->error('Stale or conflicting event. Pending review.'); return 1;
        }
        $matches=DB::table('packages')->where('china_waybill_number',$tracking)
            ->orWhere('tracking_number',$tracking)->lockForUpdate()->limit(2)->get();
        $pkg=$matches->first();
        if ($matches->count()>1 || ($pkg && ($pkg->customer_id!==$c->customer_id
            || $pkg->china_waybill_number!==$tracking || ($pkg->is_test??false)))
            || ($link && (!$pkg || $pkg->id!=$link->package_id))
            || ($r->photo_package_id && (!$pkg || $pkg->id!=$r->photo_package_id))) return 1;
        if ($this->option('automatic') && ($r->state!=='pending_review' || config('hfl_exchange.auto')!==true
            || (!$link && $pkg && $eta!==null && $pkg->eta!==null && $pkg->eta!==$eta))) return 1;
        if ($pkg && DB::table('hfl_waybill_links')->where('package_id',$pkg->id)->where('tracking_number','<>',$tracking)->exists()) return 1;
        $box=$number===null ? null : DB::table('containers')->where('container_number',$number)->lockForUpdate()->first();
        if ($box && $box->container_number!==$number) return 1;
        if ($pkg && $number!==null) {
            if ($pkg->china_container_number && $pkg->china_container_number!==$number) return 1;
            $ids=DB::table('container_packages')->where('package_id',$pkg->id)->lockForUpdate()->pluck('container_id');
            if ($ids->isNotEmpty() && (!$box || $ids->count()!==1 || $ids->first()!=$box->id)) return 1;
        }
        $creates=!$pkg || ($number!==null && !$box);
        $this->line(json_encode(['package'=>$pkg?->id??'new','container'=>$number===null?'unchanged':($box?->id??'new'),
            'status'=>$status,'eta'=>$eta,'occurred_at'=>$time]));
        if (!$this->option('approve')) return 0;
        if ($creates && !$this->option('create')) { $this->error('Creation requires --create.'); return 1; }
        $now=now();
        $fields=['updated_at'=>$now];
        if ($eta!==null) $fields['eta']=$eta;
        if ($number!==null) $fields['china_container_number']=$number;
        if (!$pkg) {
            $id=DB::table('packages')->insertGetId($fields+['customer_id'=>$c->customer_id,
                'customer_name'=>$c->full_name,'china_waybill_number'=>$tracking,'status'=>'Pending',
                'package_id'=>'TMP-'.Str::uuid(),'created_at'=>$now]);
            $num=str_pad((string)$id,6,'0',STR_PAD_LEFT);
            $fields+=['package_id'=>'PKG-'.$num,'code'=>'HFL-'.$num];
        } else { $id=$pkg->id; }
        DB::table('packages')->where('id',$id)->update($fields);
        if ($number!==null) {
            $boxId=$box?->id ?? DB::table('containers')->insertGetId(['container_number'=>$number,
                'status'=>'Pending','created_at'=>$now,'updated_at'=>$now]);
            if (!DB::table('container_packages')->where('package_id',$id)->where('container_id',$boxId)->exists()) {
                DB::table('container_packages')->insert(['package_id'=>$id,'container_id'=>$boxId,
                    'created_at'=>$now,'updated_at'=>$now]);
            }
        }
        $values=['event_id'=>$event,'occurred_utc'=>$utc,'partner_status'=>$status,'updated_at'=>$now];
        if (isset($p['weight_kg'])) $values['weight_kg']=$p['weight_kg'];
        if (isset($p['dimensions_cm'])) $values['dimensions_cm']=json_encode($p['dimensions_cm'],JSON_THROW_ON_ERROR);
        if ($link) DB::table('hfl_waybill_links')->where('id',$link->id)->update($values);
        else DB::table('hfl_waybill_links')->insert($values+['tracking_number'=>$tracking,'package_id'=>$id,'created_at'=>$now]);
        if ($q->whereIn('state',['pending_review','needs_review'])->update(['state'=>'applied','updated_at'=>$now])!==1) throw new \RuntimeException();
        $this->info('Applied to package '.$id);
        return 0;
    }
}
