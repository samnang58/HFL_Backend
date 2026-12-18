<?php

namespace App\Console\Commands;

use App\Support\YangChengCustomerReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HflYangChengCustomerReview extends Command
{
    protected $signature = 'hfl:yangcheng-customer-review {event?}';
    protected $description = 'Preview draft customer matches without approving, importing or updating any record';

    public function handle(YangChengCustomerReview $review): int
    {
        if (!YangChengCustomerReview::enabled()) {
            $this->error('Draft customer review disabled.');
            return 1;
        }
        try {
            $id = $this->argument('event');
            if ($id === null) {
                // Bounded list, no raw marks, names, tracking numbers, payloads or credentials.
                $rows = DB::table('hfl_yangcheng_inbox')->where('state','pending_review')
                    ->orderByDesc('id')->limit(50)->get(['event_id','event_type','occurred_utc']);
                foreach ($rows as $r) {
                    $this->line(json_encode(['eventId'=>$r->event_id,'eventType'=>$r->event_type,
                        'occurredUtc'=>$r->occurred_utc],JSON_THROW_ON_ERROR));
                }
                $this->info('Read-only latest 50 pending events; no ownership approved.');
                return 0;
            }
            $this->line(json_encode($review->preview($id),JSON_THROW_ON_ERROR));
            return 0;
        } catch (Throwable) {
            $this->error('Draft review unavailable. Nothing approved or imported.');
            return 1;
        }
    }
}
