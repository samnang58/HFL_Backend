<?php

namespace App\Services;

use Illuminate\Console\Scheduling\Schedule;

final class ChinaWayBillSchedule
{
    public const OVERLAP_MINUTES = 10;

    public static function admissionEnabled(): bool
    {
        return ChinaWayBillSubmissionService::admissionEnabled();
    }

    public static function register(Schedule $schedule): void
    {
        // Disabled integrations must not register a recurring
        // submission command.
        if (!self::admissionEnabled()) {
            return;
        }

        $schedule->command('china:sync')
            ->hourly()
            ->when(
                static fn (): bool => self::admissionEnabled()
            )
            ->withoutOverlapping(self::OVERLAP_MINUTES)
            ->onOneServer();
    }
}
