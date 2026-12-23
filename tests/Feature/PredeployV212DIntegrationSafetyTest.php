<?php

namespace Tests\Feature;

use App\Jobs\TelegramPackageStatusNotificationJob;
use App\Models\Customer;
use App\Models\Package;
use App\Models\TelegramCustomerLink;
use App\Models\TelegramNotificationLog;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramPackageNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class PredeployV212DIntegrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const SENTINEL = 'synthetic-private-provider-detail';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.token' => 'fake-test-token',
            'services.telegram.api_url' => 'https://telegram.test',
        ]);
        Http::preventStrayRequests();
    }

    private function assertSafeFailure(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail('Expected a sanitized exception.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage());
        }
    }

    public function test_message_http_error_does_not_expose_provider_body(): void
    {
        Http::fake(['https://telegram.test/*' => Http::response([
            'ok' => false, 'description' => self::SENTINEL,
        ], 400)]);
        $this->assertSafeFailure(fn () => app(TelegramBotService::class)->sendMessage(123, 'test'), 'Telegram request failed.');
        Http::assertSentCount(1);
    }

    public function test_connection_failure_does_not_chain_raw_exception(): void
    {
        Http::fake(function () {
            throw new ConnectionException(self::SENTINEL);
        });
        $this->assertSafeFailure(fn () => app(TelegramBotService::class)->sendMessage(123, 'test'), 'Telegram request failed.');
    }

    public function test_photo_http_error_does_not_expose_provider_body(): void
    {
        Http::fake(['https://telegram.test/*' => Http::response([
            'ok' => false, 'description' => self::SENTINEL,
        ], 503)]);
        $this->assertSafeFailure(fn () => app(TelegramBotService::class)->sendPhoto(123, 'https://example.test/photo.png'), 'Telegram request failed.');
        Http::assertSentCount(1);
    }

    private function linkedPackage(): Package
    {
        $customer = Customer::create(['customer_id' => 'TEST-V212D', 'full_name' => 'Synthetic customer', 'status' => 'Active']);
        TelegramCustomerLink::create(['verified_customer_id' => $customer->id, 'customer_id' => 'TEST-V212D', 'chat_id' => '123', 'telegram_user_id' => '123', 'linked_at' => now()]);
        return Package::create(['package_id' => 'PKG-V212D', 'tracking_number' => 'TRACK-V212D', 'customer_id' => 'TEST-V212D', 'status' => 'Pending']);
    }

    public function test_notification_failure_persists_only_safe_message(): void
    {
        $package = $this->linkedPackage();
        $bot = $this->mock(TelegramBotService::class);
        $bot->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException(self::SENTINEL));
        $this->assertSafeFailure(fn () => app(TelegramPackageNotificationService::class)->notifyStatusChanged($package, null, 'v212d-notify'), 'Telegram notification failed.');
        $this->assertDatabaseHas('telegram_notification_logs', ['event_key' => 'v212d-notify', 'status' => 'failed', 'error' => 'Telegram notification failed.']);
    }

    public function test_job_failure_keeps_safe_exception_and_failure_record(): void
    {
        $package = $this->linkedPackage();
        TelegramNotificationLog::create(['event_key' => 'v212d-job', 'package_id' => $package->id, 'customer_id' => $package->customer_id, 'old_status' => null, 'new_status' => 'Pending', 'status' => 'pending']);
        $notifications = $this->mock(TelegramPackageNotificationService::class);
        $notifications->shouldReceive('notifyStatusChanged')->once()->andThrow(new RuntimeException(self::SENTINEL));
        $job = new TelegramPackageStatusNotificationJob($package->id, null, 'v212d-job');
        $this->assertSafeFailure(fn () => $job->handle($notifications), 'Telegram notification failed.');
        $job->failed(new RuntimeException(self::SENTINEL));
        $this->assertDatabaseHas('telegram_notification_logs', ['event_key' => 'v212d-job', 'status' => 'failed', 'error' => 'Telegram notification failed.']);
        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 30, 60], $job->backoff);
    }

    public function test_operational_pipeline_requires_both_enable_flags(): void
    {
        Http::fake();
        foreach ([[false, false], [true, false], [false, true]] as [$pipeline, $sync]) {
            config(['hfl_erpnext_auto.enabled' => $pipeline, 'erpnext_sync.enabled' => $sync]);
            foreach (['--dry-run', '--apply'] as $option) {
                $this->artisan('erpnext:sync-operational', [$option => true])
                    ->expectsOutput('ERPNext operational integration is disabled.')
                    ->assertExitCode(1);
            }
        }
        Http::assertNothingSent();
    }
}
