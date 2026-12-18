<?php
namespace App\Console\Commands;

use App\Services\HflChinaMedia;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Crypt,DB};
use Illuminate\Support\Str;

final class HflChinaMediaWork extends Command
{
    protected $signature='hfl:china-media {--limit=5}';
    protected $description='Process a bounded batch of private HFL image jobs';
    public function handle(HflChinaMedia $media): int
    {
        if (!\App\Support\HflExchange::allowed() || config('hfl_media.enabled')!==true) {
            $this->error('Media disabled');
            return 1;
        }
        $failed=0;
        for ($i=0;$i<min(25,max(1,(int)$this->option('limit')));$i++) {
            $lease=(string)Str::uuid();
            $job=DB::transaction(function () use ($lease) {
                $row=DB::table('hfl_china_media')->whereIn('state',['pending','working'])
                    ->where('available_at','<=',now())->orderBy('id')->lockForUpdate()->first();
                if (!$row) return null;
                if ($row->attempts>=3) {
                    DB::table('hfl_china_media')->where('id',$row->id)->update(['state'=>'failed','lease'=>null,'updated_at'=>now()]);
                    return false;
                }
                $row->attempts++;
                DB::table('hfl_china_media')->where('id',$row->id)->update([
                    'state'=>'working','lease'=>$lease,'attempts'=>$row->attempts,
                    'available_at'=>now()->addMinutes(10),'updated_at'=>now()
                ]);
                return $row;
            });
            if ($job===null) break;
            if (!$job) { $failed++; continue; }
            $query=DB::table('hfl_china_media')->where('id',$job->id)->where('lease',$lease);
            try {
                $encrypted=DB::table('hfl_china_inbox')->where('event_id',$job->event_id)->value('encrypted_event');
                $event=json_decode(Crypt::decryptString($encrypted),true,8,JSON_THROW_ON_ERROR);
                if ($event['event_id']!==$job->event_id) throw new \RuntimeException();
                $url=$event['image_urls'][$job->slot];
                $media->host($url);
                $images=$media->variants($media->fetch($url));
                $path='hfl/china/'.$job->event_id.'/'.$job->slot.'/'.hash('sha256',$images['full'].$images['thumb']);
                $change=['state'=>'ready'];
                foreach (['full','thumb'] as $kind) {
                    $key=$path.'/'.$kind.'.jpg';
                    $media->upload($key,$images[$kind]);
                    $change[$kind.'_key']=$key;
                }
            } catch (\Throwable) {
                $failed++;
                $change=['state'=>$job->attempts>=3?'failed':'pending',
                    'available_at'=>now()->addSeconds(30*$job->attempts)];
                $this->error('Media job '.$job->id.' failed. Source URL withheld.');
            }
            if ($query->update($change+['lease'=>null,'updated_at'=>now()])!==1) $failed++;
            unset($images,$event,$url);
        }
        return $failed ? 1 : 0;
    }
}
