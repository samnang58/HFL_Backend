<?php

use Illuminate\Support\Facades\Schedule;

if (config('hfl_monitor.scheduler_heartbeat')) {
    Schedule::call(static function (): void {
        if (!touch('/tmp/hfl-scheduler-heartbeat')) {
            throw new RuntimeException('Could not write scheduler heartbeat');
        }
    })->name('HFL scheduler heartbeat')->everyMinute()->evenInMaintenanceMode();
}

// china:sync is scheduled in bootstrap/app.php

// HFL ERPNext staged-to-operational pipeline (single scheduled job).
// Do not add a second staging-only scheduler.
if (config('hfl_erpnext_auto.enabled', false)) {
    Schedule::command('erpnext:sync-operational --apply')
        ->everyFiveMinutes()
        ->withoutOverlapping(60)
        ->appendOutputTo(storage_path('logs/hfl-erpnext-pipeline.log'));
}

if (\App\Support\HflExchange::allowed() && config('hfl_exchange.schedule') === true) {
    if (config('hfl_exchange.auto') === true && config('hfl_exchange.review') === true) {
        Schedule::command('hfl:inbox-work --apply')->everyMinute()->withoutOverlapping(30);
    }
    if (config('hfl_media.enabled') === true && config('hfl_exchange.repair_media') === true) {
        Schedule::command('hfl:inbox-work --repair-media --apply')->everyFiveMinutes()->withoutOverlapping(30);
    }
    if (config('hfl_media.enabled') === true) {
        Schedule::command('hfl:china-media --limit=5')->everyMinute()->withoutOverlapping(30);
    }
    if (config('hfl_exchange.push') === true && config('china_customer_sync.enabled') === true) {
        Schedule::command('hfl:pending-customers')->everyFiveMinutes()->withoutOverlapping(30);
    }
}
