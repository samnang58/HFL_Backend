<?php

namespace App\Observers;

use App\Jobs\TelegramPackageStatusNotificationJob;
use App\Models\Package;
use Illuminate\Support\Str;

class PackageObserver
{
    // Capture the original status while Eloquent still holds it. The job waits for commit.
    public function updating(Package $package): void
    {
        if ($package->isDirty(['status','customer_id'])) {
            $package->notification_revision=(string)Str::uuid();
        }
    }

    public function updated(Package $package): void
    {
        if (!$package->wasChanged('status')) {
            return;
        }

        $newStatus = (string) $package->status;
        $oldStatus = $package->getRawOriginal('status');

        $eventKey = hash('sha256', implode('|', [
            $package->id,
            $package->notification_revision,
            (string) $oldStatus,
            $newStatus,
        ]));

        TelegramPackageStatusNotificationJob::dispatch(
            (int) $package->id,
            $oldStatus !== null ? (string) $oldStatus : null,
            $eventKey,
            (string)$package->notification_revision,
            (string)$package->customer_id,
            $newStatus
        )->onQueue('telegram-notifications');
    }
}
