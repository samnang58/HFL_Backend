<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Bounded, read-only draft consistency audit. Never approves activation or exposes IDs. */
final class YangChengIntegrityAudit
{
    private const MAX_EVENTS=250;
    private const MAX_CIPHER_BYTES=8388608;
    private const MAX_EVENT_CIPHER_BYTES=1048576;

    public function inspect(): array
    {
        if (!app()->environment(['local','testing']) || config('hfl_yangcheng.integrity_audit')!==true)
            throw new RuntimeException('Draft integrity audit disabled');
        return DB::transaction(fn()=>$this->snapshot());
    }

    private function snapshot(): array
    {
        $total=DB::table('hfl_yangcheng_inbox')->count();
        $out=['events_total'=>$total,'events_checked'=>0,'invalid_events'=>0,'key_tag_mismatch'=>0,
            'reference_mismatch'=>0,'missing_photo_jobs'=>0,'unexpected_photo_jobs'=>0,
            'orphan_references'=>0,'orphan_photo_jobs'=>0,'scan_complete'=>false,
            'activation_allowed'=>false];
        // SQL filters and length checks occur before fetching any encrypted bodies.
        $rows=DB::table('hfl_yangcheng_inbox')->select('id','event_type','refs_key_tag')
            ->selectRaw('LENGTH(encrypted_event) AS cipher_bytes')->orderBy('id')->limit(self::MAX_EVENTS+1)->get();
        if (count($rows)>self::MAX_EVENTS || $total>self::MAX_EVENTS) {
            return $out+['result'=>'scan_limit'];
        }
        $bytes=0;
        foreach ($rows as $row) {
            $size=(int)$row->cipher_bytes;
            if ($size<1 || $size>self::MAX_EVENT_CIPHER_BYTES || ($bytes+=$size)>self::MAX_CIPHER_BYTES)
                return $out+['result'=>'scan_limit'];
        }
        $tag=YangChengReferences::tag();
        foreach ($rows as $meta) {
            $row=DB::table('hfl_yangcheng_inbox')->where('id',$meta->id)->first();
            $out['events_checked']++;
            if (!$row || !is_string($row->refs_key_tag) || !hash_equals($tag,$row->refs_key_tag))
                $out['key_tag_mismatch']++;
            try {
                if (!$row || strlen($row->encrypted_event)!==(int)$meta->cipher_bytes)
                    throw new RuntimeException('Event changed');
                $verified=YangChengStoredEvent::read($row);
                $expected=YangChengReferences::rows($verified['body']);
            } catch (Throwable) {
                $out['invalid_events']++;
                continue;
            }
            $actual=DB::table('hfl_yangcheng_event_refs')->where('inbox_id',$row->id)
                ->orderBy('kind')->orderBy('ref_key')->limit(503)->get(['kind','ref_key'])
                ->map(fn($ref)=>['kind'=>$ref->kind,'ref_key'=>$ref->ref_key])->all();
            // rows() sorts by exact kind + ':' + digest. Sort the DB output in PHP as well.
            usort($actual,static fn($a,$b)=>strcmp($a['kind'].':'.$a['ref_key'],$b['kind'].':'.$b['ref_key']));
            if ($expected!==$actual) $out['reference_mismatch']++;
            $jobs=DB::table(YangChengPhotoJobs::TABLE)->where('inbox_id',$row->id)->count();
            if ($row->event_type==='PackagePhotoChanged') {
                if ($jobs===0) $out['missing_photo_jobs']++;
                elseif ($jobs!==1) $out['unexpected_photo_jobs']++;
            } elseif ($jobs!==0) $out['unexpected_photo_jobs']++;
        }
        $out['orphan_references']=DB::table('hfl_yangcheng_event_refs as r')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('hfl_yangcheng_inbox as i')->whereColumn('i.id','r.inbox_id'))->count();
        $out['orphan_photo_jobs']=DB::table(YangChengPhotoJobs::TABLE.' as j')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('hfl_yangcheng_inbox as i')->whereColumn('i.id','j.inbox_id'))->count();
        $out['scan_complete']=$out['events_checked']===$total && DB::table('hfl_yangcheng_inbox')->count()===$total;
        $issues=$out['invalid_events']+$out['key_tag_mismatch']+$out['reference_mismatch']
            +$out['missing_photo_jobs']+$out['unexpected_photo_jobs']+$out['orphan_references']+$out['orphan_photo_jobs'];
        return $out+['result'=>!$out['scan_complete']?'incomplete':($issues?'review_required':($total===0?'no_evidence':'consistent_draft'))];
    }
}
