<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Support\YangChengPhotoJobs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Staff-only, draft telemetry. Never reads encrypted bodies, URLs, or manifests. */
final class YangChengMonitor
{
    private const STATES=['pending_review','pending','processing','retry','ready','failed'];
    private const ERRORS=['event_invalid','query_failed','download_failed','image_invalid','limit_exceeded',
        'storage_failed','attempts_exhausted'];
    private const TYPES=['WarehouseReceived','PackageMeasured','PackagePhotoChanged',
        'WaybillParcelsLinked','WaybillContainerLinked','LogisticsStatusChanged'];

    public function __invoke(Request $request)
    {
        $reply=static fn(array $data,int $status=200)=>response()->json($data,$status)
            ->header('Cache-Control','private, no-store');
        if (!app()->environment(['local','testing']) || config('hfl_yangcheng.monitor')!==true)
            return $reply([],404);
        $user=$request->user();
        if (!$user instanceof User || !$user->is_active || $user->role==='china_customer_api'
            || !$user->hasPermission('china_sync.view')) return $reply([],403);
        if ($request->getQueryString()!==null) return $reply([],400);

        try {
            return $reply(DB::transaction(fn()=>$this->snapshot()));
        } catch (Throwable) {
            return $reply(['message'=>'YangCheng monitoring unavailable'],503);
        }
    }

    private function snapshot(): array
    {
        $now=now()->utc();
        $stamp=$now->format('Y-m-d H:i:s');
        $in=DB::table('hfl_yangcheng_inbox')->selectRaw('COUNT(*) AS total');
        foreach (self::TYPES as $type) {
            $in->selectRaw("COUNT(CASE WHEN event_type=? THEN 1 END) AS `$type`",[$type]);
        }
        $in->selectRaw("COUNT(CASE WHEN state='pending_review' THEN 1 END) AS awaiting_review");
        $events=(array)$in->first();
        $types=[];
        foreach (self::TYPES as $type) $types[$type]=(int)$events[$type];
        $types['other']=(int)$events['total']-array_sum($types);
        $missing=DB::table('hfl_yangcheng_inbox as i')->where('i.event_type','PackagePhotoChanged')
            ->where('i.state','pending_review')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from(YangChengPhotoJobs::TABLE.' as j')
                ->whereColumn('j.inbox_id','i.id'))->count();

        $q=DB::table(YangChengPhotoJobs::TABLE)->selectRaw('COUNT(*) AS total');
        foreach (self::STATES as $state) {
            $q->selectRaw("COUNT(CASE WHEN state=? THEN 1 END) AS `$state`",[$state]);
        }
        $q->selectRaw("COUNT(CASE WHEN state='processing' AND (lease_until IS NULL OR lease_until<=?) THEN 1 END) AS stale_claims",[$stamp])
            ->selectRaw("COUNT(CASE WHEN state='retry' AND next_attempt_at IS NOT NULL AND next_attempt_at<=? THEN 1 END) AS retry_due",[$stamp]);
        $totals=(array)$q->first();
        $states=[];
        foreach (self::STATES as $state) $states[$state]=(int)$totals[$state];
        $states['other']=(int)$totals['total']-array_sum($states);
        $recent=[];
        foreach (DB::table(YangChengPhotoJobs::TABLE)->select(['id','state','attempts','last_error_code','lease_until','next_attempt_at'])
            ->orderByDesc('id')->limit(20)->get() as $row) {
            $state=in_array($row->state,self::STATES,true)?$row->state:'other';
            $recent[]=['job_id'=>(string)$row->id,'state'=>$state,'attempts'=>(int)$row->attempts,
                'error'=>$row->last_error_code===null?null:(in_array($row->last_error_code,self::ERRORS,true)?$row->last_error_code:'other'),
                'stale_claim'=>$state==='processing' && ($row->lease_until===null || $row->lease_until<=$stamp),
                'retry_due'=>$state==='retry' && $row->next_attempt_at!==null && $row->next_attempt_at<=$stamp];
        }
        return ['mode'=>'draft_review','as_of'=>$now->toIso8601String(),
            'events'=>['total'=>(int)$events['total'],'awaiting_review'=>(int)$events['awaiting_review'],'types'=>$types],
            'jobs'=>['total'=>(int)$totals['total'],'states'=>$states,'missing'=>(int)$missing,
                'stale_claims'=>(int)$totals['stale_claims'],'retry_due'=>(int)$totals['retry_due'],'recent'=>$recent]];
    }
}
