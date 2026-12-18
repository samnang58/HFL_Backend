<?php

namespace App\Jobs;

use App\Models\Package;
use App\Models\TelegramNotificationLog;
use App\Services\Telegram\TelegramPackageNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class TelegramPackageStatusNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public int $packageId,
        public ?string $oldStatus,
        public string $eventKey,
        public ?string $revision=null,
        public ?string $owner=null,
        public ?string $expectedStatus=null
    ) {
        $this->afterCommit();
    }

    public function middleware(): array
    {
        return [(new \Illuminate\Queue\Middleware\WithoutOverlapping('hfl-telegram-'.$this->packageId))
            ->releaseAfter(12)->expireAfter(120)];
    }

    public function handle(
        TelegramPackageNotificationService $notifications
    ): void {
        try {
            $package = Package::find($this->packageId);
            if (!$package || ($this->revision!==null && ($this->revision!==$package->notification_revision
                || $this->owner!==$package->customer_id || $this->expectedStatus!==$package->status))
                || ($this->revision===null && !empty($package->notification_revision))) {
                return;
            }
            $notifications->notifyStatusChanged(
                $package,
                $this->oldStatus,
                $this->eventKey
            );
        } catch (Throwable) {
            // Queue workers persist uncaught exceptions in failed_jobs.
            // Keep retry behavior, but do not retain the original exception.
            throw new \RuntimeException('Telegram notification failed.');
        }
    }

    public function failed(Throwable $exception): void
    {
        TelegramNotificationLog::query()
            ->where('event_key', $this->eventKey)
            ->where('status','<>','sent')
            ->update([
                'status' => 'failed',
                'error' => 'Telegram notification failed.',
            ]);
    }
}
