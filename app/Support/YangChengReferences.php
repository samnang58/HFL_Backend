<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Exact, keyed lookup index for encrypted event bodies, not a business relationship. */
final class YangChengReferences
{
    private static function digest(string $kind, string $id): string
    {
        $key=config('app.key');
        if (!is_string($key) || strlen($key)<32) throw new RuntimeException('Application key required');
        return hash_hmac('sha256',"hfl-yc-ref-v1\0".$kind."\0".$id,$key);
    }

    public static function tag(): string
    {
        return self::digest('key-tag','v1');
    }

    public static function key(string $kind, string $id): string
    {
        if (!in_array($kind,['waybill','express','container','inside'],true)) throw new RuntimeException('Invalid reference kind');
        return self::digest($kind,$id);
    }

    /** Input has already passed YangChengEvent::parse. */
    public static function rows(array $e): array
    {
        $p=$e['payload']; $refs=[];
        $add=static function(string $kind,string $value) use (&$refs) {
            $key=self::key($kind,$value);
            $refs[$kind.':'.$key]=['kind'=>$kind,'ref_key'=>$key];
        };
        if (isset($e['waybillNumber'])) $add('waybill',$e['waybillNumber']);
        if (isset($p['expressId'])) $add('express',$p['expressId']);
        if ($e['eventType']==='WaybillParcelsLinked') {
            foreach ($p['parcels'] as $parcel) $add('express',$parcel['expressId']);
        }
        if ($e['eventType']==='WaybillContainerLinked') {
            $add('container',$p['containerId']); $add('inside',$p['insideNo']);
        }
        ksort($refs,SORT_STRING);
        return array_values($refs);
    }

    /** Must be called in the receiver's insert transaction. */
    public static function insertFor(int $inboxId, array $event): void
    {
        $rows=self::rows($event);
        if ($rows===[]) throw new RuntimeException('Missing event references');
        foreach (array_chunk($rows,100) as $batch) {
            DB::table('hfl_yangcheng_event_refs')->insert(array_map(
                static fn(array $r)=>$r+['inbox_id'=>$inboxId], $batch));
        }
    }
}
