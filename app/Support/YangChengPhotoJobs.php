<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class YangChengPhotoJobs
{
    public const TABLE = 'hfl_yangcheng_photo_jobs';

    // Called inside the inbox transaction. Do not acknowledge an event without its durable job.
    public static function stage(int $inboxId): int
    {
        if (DB::transactionLevel()<1) throw new RuntimeException('Inbox transaction required');
        return DB::table(self::TABLE)->insertGetId([
            'inbox_id'=>$inboxId, 'state'=>'pending_review', 'attempts'=>0,
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
    }

    public static function gate(): void
    {
        if (!app()->environment('testing') || getenv('HFL_YC_SYNTHETIC_TEST')!=='yes'
            || config('hfl_yangcheng.photo_worker')!==true) {
            throw new RuntimeException('Synthetic photo worker disabled');
        }
        $db=DB::connection();
        if (!(($db->getDriverName()==='sqlite' && $db->getDatabaseName()===':memory:')
            || ($db->getDriverName()==='mysql' && $db->getDatabaseName()==='hfl_rehearsal'
                && $db->getConfig('host')==='mysql'))) {
            throw new RuntimeException('Isolated test database required');
        }
    }

    public static function expressId(int $inboxId): string
    {
        $row=DB::table('hfl_yangcheng_inbox')->where('id',$inboxId)->first();
        if (!$row || $row->event_type!=='PackagePhotoChanged') throw new RuntimeException('Invalid photo event');
        return YangChengStoredEvent::read($row)['body']['payload']['expressId'];
    }

    // Repair a bounded batch from earlier receiver versions. Never activate the jobs.
    public static function recoverMissing(): int
    {
        self::gate();
        $ids=DB::table('hfl_yangcheng_inbox as i')->where('i.event_type','PackagePhotoChanged')
            ->where('i.state','pending_review')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from(self::TABLE.' as j')->whereColumn('j.inbox_id','i.id'))
            ->orderBy('i.id')->limit(50)->pluck('i.id');
        $count=0;
        foreach ($ids as $id) {
            $count+=DB::transaction(function() use ($id) {
                // Serialize recovery for this inbox row on MySQL.
                $row=DB::table('hfl_yangcheng_inbox')->where('id',$id)->lockForUpdate()->first();
                if (!$row || DB::table(self::TABLE)->where('inbox_id',$id)->exists()) return 0;
                self::expressId((int)$id);
                self::stage((int)$id);
                return 1;
            });
        }
        return $count;
    }

    public static function queueFixture(int $id): bool
    {
        self::gate();
        return DB::transaction(function() use ($id) {
            $job=DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
            if (!$job || $job->state!=='pending_review' || (int)$job->attempts!==0) return false;
            self::expressId((int)$job->inbox_id);
            return DB::table(self::TABLE)->where('id',$id)->where('state','pending_review')
                ->where('attempts',0)->update(['state'=>'pending','updated_at'=>now()])===1;
        });
    }
}
