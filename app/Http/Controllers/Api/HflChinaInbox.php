<?php
namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Services\ChinaCustomerSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB,Validator};
use Illuminate\Database\UniqueConstraintViolationException;

final class HflChinaInbox
{
    public function __invoke(Request $r, ChinaCustomerSyncService $service)
    {
        $reply = fn($code,$state) => response()->json(['state'=>$state],$code)
            ->header('Cache-Control','no-store');
        $secret = (string)config('hfl_exchange.secret');
        if (!\App\Support\HflExchange::allowed() || config('hfl_exchange.receive') !== true
            || strlen($secret)<32 || $secret===config('china_customer_sync.token')) {
            return $reply(404,'disabled');
        }
        $raw = $r->getContent();
        if (strlen($raw)>65536) return $reply(413,'too_large');
        if (!$r->isJson() || $r->getQueryString()) return $reply(400,'json_required');
        $ts = (string)$r->header('X-HFL-Timestamp');
        $sig = (string)$r->header('X-HFL-Signature');
        if (!preg_match('/^[0-9]{10}$/D',$ts) || abs(time()-(int)$ts)>300
            || !hash_equals(hash_hmac('sha256',$ts.'.'.$raw,$secret),$sig)) {
            return $reply(401,'unauthorized');
        }
        $p = json_decode($raw,true,8);
        $fields = [
            'event_id'=>'required|uuid|lowercase',
            'customer_id'=>['required','string','regex:/^[A-Z0-9]{3,20}$/D'],
            'shipping_mark'=>'required|string|same:customer_id',
            'tracking_number'=>['required','string','regex:/^[A-Za-z0-9._-]{1,64}$/D'],
            'container_number'=>['sometimes','string','regex:/^[A-Za-z0-9._-]{1,40}$/D'],
            'status'=>'required|in:received,loaded,in_transit,arrived',
            'occurred_at'=>'required|date_format:Y-m-d\\TH:i:s\\Z',
            'eta_kh'=>'sometimes|date_format:Y-m-d',
            'weight_kg'=>'sometimes|numeric|gt:0|max:100000',
            'dimensions_cm'=>'sometimes|array:length,width,height|required_array_keys:length,width,height',
            'dimensions_cm.*'=>'numeric|gt:0|max:10000',
            'image_urls'=>'sometimes|array|list|max:12',
            'image_urls.*'=>'required|string|max:2048|url:https|distinct',
        ];
        if (!is_array($p) || array_diff_key($p,$fields) || Validator::make($p,$fields)->fails()) {
            return $reply(422,'invalid_event');
        }
        foreach ($p['image_urls'] ?? [] as $url) {
            $parts = parse_url($url);
            if (!$parts || empty($parts['host']) || $parts['host']!==config('hfl_exchange.image_host')
                || ($parts['port']??443)!==443 || isset($parts['user']) || isset($parts['fragment'])) {
                return $reply(422,'invalid_image_source');
            }
        }
        $hash = hash('sha256',$raw);
        $prior = fn()=>DB::table('hfl_china_inbox')->where('event_id',$p['event_id'])->value('body_hash');
        $duplicate = fn($h)=>$h===$hash ? $reply(200,'duplicate') : $reply(409,'conflict');
        if ($existing=$prior()) return $duplicate($existing);
        try {
            return DB::transaction(function () use ($p,$service,$hash,$raw,$reply) {
                $c=Customer::where('customer_id',$p['customer_id'])->lockForUpdate()->first();
                if (!$c || $c->customer_id!==$p['customer_id']) return $reply(422,'customer_not_eligible');
                try { $customer=$service->buildPayload($c); }
                catch (\InvalidArgumentException) { return $reply(422,'customer_not_eligible'); }
                if ($customer['status']!=='active') return $reply(422,'customer_not_eligible');
                DB::table('hfl_china_inbox')->insert([
                    'event_id'=>$p['event_id'],'body_hash'=>$hash,'customer_pk'=>$c->id,
                    'tracking_number'=>$p['tracking_number'],'encrypted_event'=>Crypt::encryptString($raw),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                if (\App\Support\HflExchange::allowed() && config('hfl_media.enabled')===true) {
                    foreach (array_keys($p['image_urls'] ?? []) as $slot) {
                        DB::table('hfl_china_media')->insert([
                            'event_id'=>$p['event_id'],'slot'=>$slot,'available_at'=>now(),
                            'created_at'=>now(),'updated_at'=>now(),
                        ]);
                    }
                }
                return $reply(202,'pending_review');
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($existing=$prior()) return $duplicate($existing);
            throw $e;
        }
    }
}
