<?php

namespace App\Console\Commands;

use App\Services\ChinaWayBillSubmissionService;
use Illuminate\Console\Command;

final class CheckQueueReadiness extends Command
{
    protected $signature = 'hfl:queue-preflight';

    protected $description = 'Check the inactive HFL queue deployment configuration without connecting to services';

    public function handle(): int
    {
        $ordinary = config('queue.connections.database');
        $defaultDb = config('database.default');
        $failed = config('queue.failed');
        $cache = config('cache.default');
        $sharedCache = in_array($cache, ['database', 'redis'], true)
            && config('cache.stores.'.$cache.'.driver') === $cache;
        $ordinaryValid = is_array($ordinary)
            && ($ordinary['driver'] ?? null) === 'database'
            && is_string($defaultDb) && trim($defaultDb) !== ''
            && is_array(config('database.connections.'.$defaultDb))
            && array_key_exists('connection', $ordinary)
            && in_array($ordinary['connection'], [null, $defaultDb], true)
            && ($ordinary['table'] ?? null) === 'jobs'
            && ($ordinary['queue'] ?? null) === 'default';
        // Match the current ordinary worker examples (60-second maximum).
        $retry = is_array($ordinary) ? ($ordinary['retry_after'] ?? null) : null;
        $checks = [
            'Default queue connection' => config('queue.default') === 'database',
            'Ordinary queue mapping' => $ordinaryValid,
            'Ordinary reservation timeout' => is_int($retry) && $retry > 60,
            'Dedicated WayBill queue mapping' => ChinaWayBillSubmissionService::queueConfigurationValid(
                config('queue.connections.china-waybills')
            ),
            'Failed job storage mapping' => is_array($failed)
                && ($failed['driver'] ?? null) === 'database-uuids'
                && is_string($defaultDb) && trim($defaultDb) !== ''
                && ($failed['database'] ?? null) === $defaultDb
                && ($failed['table'] ?? null) === 'failed_jobs',
            'Shared scheduler cache configuration' => $sharedCache,
            'WayBill admission disabled' => config('china_waybill.background_submission_enabled') === false,
            'China integration disabled' => config('hfl_erpnext_auto.china_sync_enabled') === false
                && config('china_waybill.mode') === 'disabled',
            'China customer integration disabled' => config('china_customer_sync.enabled') === false,
            'ERPNext pipeline disabled' => config('hfl_erpnext_auto.enabled') === false,
        ];

        $this->line('HFL queue preflight: CONFIGURATION ONLY / READ ONLY');
        $ok = true;
        foreach ($checks as $label => $passed) {
            if ($passed) {
                $this->info('PASS: '.$label);
            } else {
                $this->error('FAIL: '.$label);
                $ok = false;
            }
        }
        $this->line('No queue connections, job handlers, or provider requests are made by this command.');
        $this->line('Worker liveness, PCNTL, shared cache connectivity, database identity and pending jobs are not verified.');
        $this->line('This result is not permission to activate workers or integrations.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
