<?php

namespace App\Support;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Throwable;

/**
 * Synthetic-only worker core. The caller supplies fixture transports; there is
 * deliberately no HTTP client, token lookup, live disk, scheduler or gallery link.
 */
final class YangChengPhotoWorker
{
    private const MAX_ATTEMPTS=3;
    private const LEASE_SECONDS=300;
    private const MAX_IMAGES=10;
    private const MAX_IMAGE_BYTES=8388608;
    private const MAX_TOTAL_BYTES=25165824;

    public function __construct(private ?Closure $clock=null) {}

    private function time(): DateTimeImmutable
    {
        return ($this->clock ? ($this->clock)() : new DateTimeImmutable('now'))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    private function claim(int $id): ?object
    {
        return DB::transaction(function() use ($id) {
            $row=DB::table(YangChengPhotoJobs::TABLE)->where('id',$id)->lockForUpdate()->first();
            $now=$this->time();
            $stamp=$now->format('Y-m-d H:i:s');
            if (!$row) return null;
            $due=$row->state==='pending'
                || ($row->state==='retry' && $row->next_attempt_at!==null && $row->next_attempt_at<=$stamp)
                || ($row->state==='processing' && $row->lease_until!==null && $row->lease_until<=$stamp);
            if (!$due) return null;
            $cas=DB::table(YangChengPhotoJobs::TABLE)->where('id',$id)->where('state',$row->state)
                ->where('attempts',$row->attempts)->where('claim_id',$row->claim_id);
            if ((int)$row->attempts>=self::MAX_ATTEMPTS) {
                $cas->update(['state'=>'failed','claim_id'=>null,'lease_until'=>null,'next_attempt_at'=>null,
                    'last_error_code'=>'attempts_exhausted','updated_at'=>now()]);
                return null;
            }
            $changes=['state'=>'processing','attempts'=>(int)$row->attempts+1,'claim_id'=>(string)Str::uuid(),
                'lease_until'=>$now->modify('+'.self::LEASE_SECONDS.' seconds')->format('Y-m-d H:i:s'),
                'next_attempt_at'=>null,'last_error_code'=>null,'updated_at'=>now()];
            if ($cas->update($changes)!==1) return null;
            return (object)array_replace((array)$row,$changes);
        });
    }

    private function owns(object $job)
    {
        return DB::table(YangChengPhotoJobs::TABLE)->where('id',$job->id)->where('state','processing')
            ->where('claim_id',$job->claim_id)->where('attempts',$job->attempts)
            ->where('lease_until','>',$this->time()->format('Y-m-d H:i:s'));
    }

    private function finish(object $job,string $state,?string $error=null,?array $manifest=null): string
    {
        $next=null;
        if ($state==='retry') {
            if ($job->attempts>=self::MAX_ATTEMPTS) $state='failed';
            else $next=$this->time()->modify('+'.(60*$job->attempts).' seconds')->format('Y-m-d H:i:s');
        }
        return $this->owns($job)->update([
            'state'=>$state,'last_error_code'=>$error,'claim_id'=>null,'lease_until'=>null,
            'next_attempt_at'=>$next,'manifest'=>$manifest===null?null:json_encode($manifest,JSON_THROW_ON_ERROR),
            'updated_at'=>now(),
        ])===1 ? $state : 'lease_lost';
    }

    // Local fixture object sink only. Exact immutable keys and readback verification.
    public static function putFixture(FilesystemAdapter $disk,array $object): bool
    {
        YangChengPhotoJobs::gate();
        $key=$object['key'];
        if (!($disk->getAdapter() instanceof LocalFilesystemAdapter)
            || preg_match('~\Adraft/yangcheng/v1/[0-9a-f]{64}/[0-9a-f]{64}/(full|thumb)\.jpg\z~D',$key)!==1
            || $object['visibility']!=='private' || $object['contentType']!=='image/jpeg'
            || !hash_equals($object['sha256'],hash('sha256',$object['bytes']))) {
            throw new RuntimeException('Invalid fixture object');
        }
        if (!$disk->exists($key) && !$disk->put($key,$object['bytes'],'private'))
            throw new RuntimeException('Fixture write failed');
        if ($disk->getVisibility($key)!=='private' || $disk->size($key)!==strlen($object['bytes'])
            || !hash_equals($object['sha256'],hash('sha256',$disk->get($key))))
            throw new RuntimeException('Fixture verification failed');
        return true;
    }

    public function runOne(int $id,Closure $query,Closure $download,Closure $store): string
    {
        YangChengPhotoJobs::gate();
        if (config('hfl_yangcheng.query_review')!==true || config('hfl_yangcheng.photo_review')!==true)
            throw new RuntimeException('Fixture query and photo review disabled');
        $job=$this->claim($id);
        if (!$job) return 'not_claimed';
        try { $expressId=YangChengPhotoJobs::expressId((int)$job->inbox_id); }
        catch (Throwable) { return $this->finish($job,'failed','event_invalid'); }
        try {
            $response=$query($expressId);
            $urls=(new YangChengQueryDraft())->response('packages/photos',$expressId,
                $response['status'],$response['contentType'],$response['body'])['data'];
        } catch (Throwable) { return $this->finish($job,'retry','query_failed'); }
        if (count($urls)>self::MAX_IMAGES) return $this->finish($job,'failed','limit_exceeded');
        $manifest=[]; $total=0;
        foreach ($urls as $url) {
            if (!$this->owns($job)->exists()) return 'lease_lost';
            try { $bytes=$download($url); if (!is_string($bytes)) throw new RuntimeException('Invalid fixture transfer'); }
            catch (Throwable) { return $this->finish($job,'retry','download_failed'); }
            $total+=strlen($bytes);
            if (strlen($bytes)>self::MAX_IMAGE_BYTES || $total>self::MAX_TOTAL_BYTES)
                return $this->finish($job,'failed','limit_exceeded');
            try { $objects=(new YangChengPhotoDraft())->prepare($expressId,$url,$bytes); }
            catch (Throwable) { return $this->finish($job,'failed','image_invalid'); }
            unset($bytes);
            foreach ($objects as $kind=>$object) {
                if (!$this->owns($job)->exists()) return 'lease_lost';
                if (isset($manifest[$object['key']])) continue;
                try { if ($store($object)!==true) throw new RuntimeException('Fixture write not verified'); }
                catch (Throwable) { return $this->finish($job,'retry','storage_failed'); }
                $manifest[$object['key']]=['key'=>$object['key'],'kind'=>$kind,
                    'sha256'=>$object['sha256'],'bytes'=>strlen($object['bytes'])];
            }
            unset($objects,$object);
        }
        // Even an empty list is an observation, never a deletion of existing gallery photos.
        return $this->finish($job,'ready',null,array_values($manifest));
    }
}
