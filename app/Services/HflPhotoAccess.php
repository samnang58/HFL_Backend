<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Storage};

class HflPhotoAccess
{
    public function enabled(): bool
    {
        return \App\Support\HflExchange::allowed() && config('hfl_media.gallery')===true;
    }

    public function package(int $id): ?object
    {
        $p=DB::table('packages')->where('id',$id)->first();
        if (!$p || !$p->customer_id) return null;
        $c=DB::table('customers')->where('customer_id',$p->customer_id)->first();
        $tracking=trim((string)($p->china_waybill_number??'')) ?: (string)$p->tracking_number;
        if (!$c || $c->customer_id!==$p->customer_id || $c->customer_code!==$c->customer_id
            || strtolower(trim((string)$c->status))!=='active' || $tracking==='') return null;
        return (object)['customer'=>$c,'tracking'=>$tracking];
    }

    public function matches(object $p,object $event): bool
    {
        return (int)$event->customer_pk===(int)$p->customer->id && $event->tracking_number===$p->tracking;
    }

    public function sign(string $key): string
    {
        if (!\App\Support\HflExchange::storage() || config('filesystems.disks.s3.driver')!=='s3') {
            throw new \RuntimeException('Signing disabled');
        }
        $url=Storage::disk('s3')->temporaryUrl($key,now()->addSeconds(120));
        if (!str_starts_with($url,'https://')) throw new \RuntimeException('HTTPS required');
        return $url;
    }
}
