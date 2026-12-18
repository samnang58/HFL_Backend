<?php

namespace App\Console\Commands;

use App\Support\YangChengIntegrityAudit;
use Illuminate\Console\Command;
use Throwable;

final class HflYangChengIntegrityAudit extends Command
{
    protected $signature='hfl:yangcheng-integrity-audit';
    protected $description='Read-only bounded audit of encrypted draft events, reference index and photo jobs';

    public function handle(YangChengIntegrityAudit $audit): int
    {
        try {
            $summary=$audit->inspect();
            $this->line(json_encode($summary,JSON_THROW_ON_ERROR));
            return $summary['result']==='consistent_draft'?0:1;
        } catch (Throwable) {
            $this->error('Draft audit unavailable; check local configuration and schema. No records changed.');
            return 1;
        }
    }
}
