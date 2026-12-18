<?php

namespace App\Console\Commands;

use App\Support\YangChengLogisticsReview;
use Illuminate\Console\Command;
use Throwable;

final class HflYangChengLogisticsReview extends Command
{
    protected $signature='hfl:yangcheng-logistics-review {waybill}';
    protected $description='Local-only draft waybill evidence preview; no package or customer import';

    public function handle(YangChengLogisticsReview $review): int
    {
        try {
            $this->line(json_encode($review->preview($this->argument('waybill')),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            return 0;
        } catch (Throwable) {
            $this->error('Draft logistics review unavailable; check scope, event integrity or index. No records applied.');
            return 1;
        }
    }
}
