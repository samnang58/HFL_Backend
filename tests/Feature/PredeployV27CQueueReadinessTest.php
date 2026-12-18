<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PredeployV27CQueueReadinessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $database = config('database.default');
        config([
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database', 'connection' => null,
                'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90,
            ],
            'queue.connections.china-waybills' => [
                'driver' => 'database', 'connection' => null,
                'table' => 'jobs', 'queue' => 'china-waybills',
                'retry_after' => 960, 'after_commit' => false,
            ],
            'queue.failed' => [
                'driver' => 'database-uuids', 'database' => $database,
                'table' => 'failed_jobs',
            ],
            'cache.default' => 'database',
            'cache.stores.database.driver' => 'database',
            'china_waybill.background_submission_enabled' => false,
            'china_waybill.mode' => 'disabled',
            'hfl_erpnext_auto.china_sync_enabled' => false,
            'china_customer_sync.enabled' => false,
            'hfl_erpnext_auto.enabled' => false,
        ]);
    }

    private function rejects(string $label): void
    {
        $this->artisan('hfl:queue-preflight')
            ->expectsOutput('FAIL: '.$label)
            ->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_inactive_configuration_passes_without_network(): void
    {
        $this->artisan('hfl:queue-preflight')
            ->expectsOutput('PASS: Dedicated WayBill queue mapping')
            ->expectsOutput('This result is not permission to activate workers or integrations.')
            ->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_sync_default_is_rejected(): void
    {
        config(['queue.default' => 'sync']);
        $this->rejects('Default queue connection');
    }

    public function test_wrong_ordinary_queue_mapping_is_rejected(): void
    {
        $original = config('queue.connections.database');
        foreach ([['queue' => 'china-waybills'], ['table' => 'wrong_jobs'],
            ['connection' => 'other-db'], ['driver' => 'redis']] as $change) {
            config(['queue.connections.database' => array_replace($original, $change)]);
            $this->rejects('Ordinary queue mapping');
        }
    }

    public function test_reservation_timeout_must_exceed_worker_timeout(): void
    {
        foreach ([0, 60, '90', null] as $value) {
            config(['queue.connections.database.retry_after' => $value]);
            $this->rejects('Ordinary reservation timeout');
        }
        config(['queue.connections.database.retry_after' => 61]);
        $this->artisan('hfl:queue-preflight')->assertExitCode(0);
    }

    public function test_dedicated_queue_retains_existing_contract(): void
    {
        config(['queue.connections.china-waybills.retry_after' => 900]);
        $this->rejects('Dedicated WayBill queue mapping');
    }

    public function test_failed_job_storage_is_required(): void
    {
        config(['queue.failed.driver' => 'null']);
        $this->rejects('Failed job storage mapping');
    }

    public function test_process_local_cache_is_not_approved_for_scheduler(): void
    {
        config(['cache.default' => 'array']);
        $this->rejects('Shared scheduler cache configuration');
    }

    public function test_pre_activation_flags_must_remain_disabled(): void
    {
        $cases = [
            'china_waybill.background_submission_enabled' => 'WayBill admission disabled',
            'hfl_erpnext_auto.china_sync_enabled' => 'China integration disabled',
            'china_customer_sync.enabled' => 'China customer integration disabled',
            'hfl_erpnext_auto.enabled' => 'ERPNext pipeline disabled',
        ];
        foreach ($cases as $key => $label) {
            config([$key => true]);
            $this->rejects($label);
            config([$key => false]);
        }
        config(['china_waybill.mode' => 'real']);
        $this->rejects('China integration disabled');
    }
}
