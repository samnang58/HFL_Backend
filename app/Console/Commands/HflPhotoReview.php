<?php
namespace App\Console\Commands;

use App\Services\HflPhotoAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HflPhotoReview extends Command
{
    protected $signature='hfl:photo-review {event} {package} {--approve} {--revoke}';
    protected $description='Bind reviewed event photos to a verified package or revoke the binding';
    public function handle(HflPhotoAccess $access): int
    {
        $event=(string)$this->argument('event');
        $id=(string)$this->argument('package');
        if (!\App\Support\HflExchange::allowed() || !Str::isUuid($event)
            || !preg_match('/^[1-9][0-9]{0,17}$/D',$id) || ($this->option('approve') && $this->option('revoke'))) return 1;
        return DB::transaction(function () use ($access,$event,$id) {
            $q=DB::table('hfl_china_inbox')->where('event_id',$event);
            $row=(clone $q)->lockForUpdate()->first();
            if (!$row) return 1;
            if ($this->option('revoke')) {
                return $q->where('photo_package_id',$id)->update(['photo_package_id'=>null,'updated_at'=>now()])===1 ? 0 : 1;
            }
            $p=$access->package((int)$id);
            if (!$access->enabled() || !$p || !$access->matches($p,$row)
                || !DB::table('hfl_china_media')->where('event_id',$event)->where('state','ready')->exists()) return 1;
            if (!$this->option('approve')) {
                $this->info('Customer and tracking match. Preview only.');
                return 0;
            }
            return $q->whereNull('photo_package_id')->update(['photo_package_id'=>$id,'updated_at'=>now()])===1 ? 0 : 1;
        });
    }
}
