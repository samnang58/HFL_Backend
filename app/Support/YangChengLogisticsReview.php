<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Local-only, bounded evidence projection. Never establishes customer or operational ownership. */
final class YangChengLogisticsReview
{
    private const MAX_EVENTS = 96;
    private const MAX_BYTES = 2097152;

    public static function enabled(): bool
    {
        return app()->environment(['local','testing']) && config('hfl_yangcheng.logistics_review')===true;
    }

    public function preview(string $waybill): array
    {
        if (!self::enabled() || trim($waybill)==='' || mb_strlen($waybill,'UTF-8')>128
            || preg_match('/[\p{Cc}\p{Cf}]/u',$waybill)!==0) throw new RuntimeException('Review unavailable');
        return DB::transaction(fn()=>$this->inspect($waybill));
    }

    private function lookup(array $refs,int $high): array
    {
        if ($refs===[]) return [];
        $ids=DB::table('hfl_yangcheng_event_refs')->where('inbox_id','<=',$high)
            ->where(function($q) use ($refs) {
                foreach ($refs as $kind=>$values) {
                    if ($values===[]) continue;
                    $hashes=array_values(array_unique(array_map(fn($v)=>YangChengReferences::key($kind,$v),$values)));
                    $q->orWhere(fn($part)=>$part->where('kind',$kind)->whereIn('ref_key',$hashes));
                }
            })->distinct()->limit(self::MAX_EVENTS+1)->pluck('inbox_id')->map(fn($id)=>(int)$id)->all();
        if (count($ids)>self::MAX_EVENTS) throw new RuntimeException('Too many events for bounded draft review');
        return $ids;
    }

    private function load(array $ids,int &$bytes): array
    {
        if ($ids===[]) return [];
        $events=[];
        // Small chunks cap the ciphertext fetched in each database round trip.
        foreach (DB::table('hfl_yangcheng_inbox')->whereIn('id',$ids)->orderBy('id')->lazy(4) as $row) {
            $stored=YangChengStoredEvent::read($row);
            $bytes+=$stored['bytes'];
            if ($bytes>self::MAX_BYTES || $row->refs_key_tag!==YangChengReferences::tag()) throw new RuntimeException('Index or size review required');
            $actual=DB::table('hfl_yangcheng_event_refs')->where('inbox_id',$row->id)
                ->orderBy('kind')->orderBy('ref_key')->get(['kind','ref_key'])->map(fn($x)=>(array)$x)->all();
            if ($actual!==YangChengReferences::rows($stored['body'])) throw new RuntimeException('Reference index mismatch');
            $events[(int)$row->id]=$stored;
        }
        if (count($events)!==count($ids)) throw new RuntimeException('Incomplete event set');
        return $events;
    }

    private function inspect(string $waybill): array
    {
        $high=(int)DB::table('hfl_yangcheng_inbox')->max('id');
        // Old events, incomplete backfills or key rotations must not disappear from review.
        if (DB::table('hfl_yangcheng_inbox')->where('id','<=',$high)->where(function($q) {
            $q->whereNull('refs_key_tag')->orWhere('refs_key_tag','<>',YangChengReferences::tag());
        })->exists()) throw new RuntimeException('Unindexed history; review/rebuild required');
        $bytes=0;
        $direct=$this->load($this->lookup(['waybill'=>[$waybill]],$high),$bytes);
        $snapshot=null; $containers=[]; $statuses=[]; $issues=[];
        $flag=static function(string $label) use (&$issues) { $issues[$label]=true; };
        foreach ($direct as $stored) {
            $e=$stored['body']; $p=$e['payload'];
            if (($e['waybillNumber']??null)!==$waybill) throw new RuntimeException('No exact waybill reference');
            switch ($e['eventType']) {
                case 'WaybillParcelsLinked':
                    $next=[];
                    foreach ($p['parcels'] as $parcel) $next['id:'.$parcel['expressId']]=$parcel['expressNo'];
                    ksort($next,SORT_STRING);
                    if ($snapshot!==null && $snapshot!==$next) $flag('parcel_snapshot_conflict');
                    $snapshot??=$next;
                    break;
                case 'WaybillContainerLinked':
                    $key=json_encode([$p['containerId'],$p['insideNo']],JSON_THROW_ON_ERROR);
                    $containers[$key]=['containerId'=>$p['containerId'],'insideNo'=>$p['insideNo']];
                    break;
                case 'LogisticsStatusChanged':
                    $key='id:'.$p['trackingEventId'];
                    $obs=['trackingEventId'=>$p['trackingEventId'],'statusCode'=>$p['statusCode'],
                        'occurredUtc'=>$stored['metadata']['occurred_utc']];
                    if (isset($statuses[$key]) && $statuses[$key]!==$obs) $flag('tracking_event_conflict');
                    $statuses[$key]??=$obs;
                    break;
            }
        }
        if (!$direct) $flag('no_waybill_events');
        if ($snapshot===null) $flag('awaiting_parcel_links');
        if (!$containers) $flag('no_container_link_observed');
        if (count($snapshot??[])>50 || count($containers)>20) throw new RuntimeException('Draft review exceeds link limit');
        $parcelIds=array_map(fn($key)=>substr($key,3),array_keys($snapshot??[]));
        $refs=['express'=>$parcelIds,'container'=>array_column($containers,'containerId'),'inside'=>array_column($containers,'insideNo')];
        // When all categories are empty, avoid an unconstrained query.
        $refs=array_filter($refs,fn($v)=>$v!==[]);
        $otherIds=array_values(array_diff($this->lookup($refs,$high),array_keys($direct)));
        if (count($otherIds)+count($direct)>self::MAX_EVENTS) throw new RuntimeException('Draft review exceeds event limit');
        $all=$direct+$this->load($otherIds,$bytes);
        $observations=[]; $containerIds=[]; $insideNos=[];
        foreach ($all as $stored) {
            $e=$stored['body']; $p=$e['payload'];
            if ($e['eventType']==='WaybillParcelsLinked') {
                foreach ($p['parcels'] as $parcel) {
                    $key='id:'.$parcel['expressId'];
                    if (isset($snapshot[$key]) && $e['waybillNumber']!==$waybill)
                        $flag('express_linked_to_other_waybill');
                }
            } elseif ($e['eventType']==='WaybillContainerLinked') {
                $id='id:'.$p['containerId']; $inside='id:'.$p['insideNo'];
                if (isset($containerIds[$id]) && $containerIds[$id]!==$p['insideNo']) $flag('container_id_conflict');
                if (isset($insideNos[$inside]) && $insideNos[$inside]!==$p['containerId']) $flag('inside_no_conflict');
                $containerIds[$id]=$p['insideNo']; $insideNos[$inside]=$p['containerId'];
            } elseif (isset($p['expressId']) && isset($snapshot['id:'.$p['expressId']])) {
                $observations['id:'.$p['expressId']][]=$stored;
            }
        }
        $parcels=[];
        if (!isset($issues['parcel_snapshot_conflict'])) {
            if (count(array_unique($snapshot??[],SORT_STRING))!==count($snapshot??[])) $flag('shared_tracking_number');
            foreach ($snapshot??[] as $key=>$number) {
                $receipts=[]; $measurements=[]; $marks=[]; $photoEvents=0; $parcelIssues=[];
                foreach ($observations[$key]??[] as $stored) {
                    $e=$stored['body']; $p=$e['payload'];
                    if ($e['eventType']==='WarehouseReceived') {
                        if ($p['expressNo']!==$number) $parcelIssues['tracking_number_conflict']=true;
                        $receipts[$p['receivedAt']]=true;
                    } elseif ($e['eventType']==='PackageMeasured') {
                        $marks['mark:'.$p['marks']]=true;
                        $time=$stored['metadata']['occurred_utc'];
                        $obs=array_intersect_key($p,array_flip(['lengthCm','widthCm','heightCm','weightKg','volumeM3']));
                        if (isset($measurements[$time]) && $measurements[$time]!==$obs) $parcelIssues['measurement_time_conflict']=true;
                        $measurements[$time]??=$obs;
                    } elseif ($e['eventType']==='PackagePhotoChanged') $photoEvents++;
                }
                if (count($receipts)>1) $parcelIssues['receipt_time_conflict']=true;
                if (count($marks)>1) $parcelIssues['marks_changed']=true;
                if (!$receipts) $parcelIssues['awaiting_receipt_evidence']=true;
                if (!$measurements) $parcelIssues['awaiting_measurement']=true;
                krsort($measurements,SORT_STRING);
                $latest=array_key_first($measurements);
                $measurement=($latest!==null && !isset($parcelIssues['measurement_time_conflict']) && !isset($parcelIssues['marks_changed']))
                    ? $measurements[$latest]+['occurredUtc'=>$latest] : null;
                foreach (array_keys($parcelIssues) as $issue) $flag($issue);
                $parcels[]=['expressId'=>substr($key,3),'expressNo'=>$number,
                    'chinaReceiptObserved'=>count($receipts)===1 && !isset($parcelIssues['tracking_number_conflict']),
                    'measurementObservation'=>$measurement,'photoChangeEvents'=>$photoEvents,'issues'=>array_keys($parcelIssues)];
            }
        }
        ksort($containers,SORT_STRING);
        $timeline=array_values($statuses);
        usort($timeline,fn($a,$b)=>[$a['occurredUtc'],$a['trackingEventId']]<=>[$b['occurredUtc'],$b['trackingEventId']]);
        if (isset($issues['tracking_event_conflict'])) $timeline=[];
        return ['draftOnly'=>true,'approved'=>false,'customerBinding'=>'unconfirmed',
            'waybillNumber'=>$waybill,'asOfInboxId'=>$high,'eventCount'=>count($all),'parcels'=>$parcels,
            'containers'=>array_values($containers),'trackingObservations'=>$timeline,'eta'=>null,
            'issues'=>array_keys($issues)];
    }
}
