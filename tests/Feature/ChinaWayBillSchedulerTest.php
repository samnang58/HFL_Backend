<?php

namespace Tests\Feature;

use App\Services\ChinaWayBillSchedule;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChinaWayBillSchedulerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'china_waybill.background_submission_enabled' => false,
            'hfl_erpnext_auto.china_sync_enabled' => false,
            'china_waybill.mode' => 'disabled',
        ]);

        Http::preventStrayRequests();
        Http::fake();
    }

    private function setAdmission(
        bool $background,
        bool $integration,
        string $mode
    ): void {
        config([
            'china_waybill.background_submission_enabled' => $background,
            'hfl_erpnext_auto.china_sync_enabled' => $integration,
            'china_waybill.mode' => $mode,
        ]);
    }

    private function registeredSchedule(): Schedule
    {
        $schedule = new Schedule();

        ChinaWayBillSchedule::register($schedule);

        return $schedule;
    }

    public function test_disabled_admission_never_registers_schedule(): void
    {
        $cases = [
            [false, false, 'disabled'],
            [false, false, 'real'],
            [false, true, 'disabled'],
            [false, true, 'real'],
            [true, false, 'disabled'],
            [true, false, 'real'],
            [true, true, 'disabled'],
            [true, true, 'mock'],
            [true, true, ''],
        ];

        foreach ($cases as [$background, $integration, $mode]) {
            $this->setAdmission(
                $background,
                $integration,
                $mode
            );

            $this->assertFalse(
                ChinaWayBillSchedule::admissionEnabled()
            );

            $this->assertCount(
                0,
                $this->registeredSchedule()->events()
            );
        }

        Http::assertNothingSent();
    }

    public function test_enabled_schedule_has_expected_policy(): void
    {
        $this->setAdmission(true, true, 'real');

        $this->assertTrue(
            ChinaWayBillSchedule::admissionEnabled()
        );

        $events = $this->registeredSchedule()->events();

        $this->assertCount(1, $events);

        $event = $events[0];

        $this->assertStringContainsString(
            'china:sync',
            $event->command
        );

        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
        $this->assertTrue($event->onOneServer);

        Http::assertNothingSent();
    }

    public function test_runtime_guard_rechecks_admission(): void
    {
        $this->setAdmission(true, true, 'real');

        $event = $this->registeredSchedule()->events()[0];

        $this->assertTrue(
            $event->filtersPass($this->app)
        );

        foreach ([
            [false, true, 'real'],
            [true, false, 'real'],
            [true, true, 'disabled'],
            [true, true, 'mock'],
        ] as [$background, $integration, $mode]) {
            $this->setAdmission(
                $background,
                $integration,
                $mode
            );

            $this->assertFalse(
                $event->filtersPass($this->app)
            );
        }

        $this->setAdmission(true, true, 'real');

        $this->assertTrue(
            $event->filtersPass($this->app)
        );

        Http::assertNothingSent();
    }

    public function test_existing_overlap_mutex_blocks_command(): void
    {
        $this->setAdmission(true, true, 'real');

        $this->assertSame('array', config('cache.default'));

        $event = $this->registeredSchedule()->events()[0];

        $mutex = app(CacheEventMutex::class);

        $this->assertTrue(
            $event->filtersPass($this->app)
        );

        $this->assertTrue($mutex->create($event));

        try {
            $this->assertTrue($mutex->exists($event));

            $this->assertFalse(
                $event->filtersPass($this->app)
            );

            $this->assertFalse($mutex->create($event));
        } finally {
            // Release only this synthetic in-memory mutex.
            $mutex->forget($event);
        }

        $this->assertFalse($mutex->exists($event));

        $this->assertTrue(
            $event->filtersPass($this->app)
        );

        Http::assertNothingSent();
    }

    public function test_admission_requires_boolean_flags(): void
    {
        $this->setAdmission(true, true, 'real');

        config([
            'china_waybill.background_submission_enabled' => 'true',
        ]);

        $this->assertFalse(
            ChinaWayBillSchedule::admissionEnabled()
        );

        $this->assertCount(
            0,
            $this->registeredSchedule()->events()
        );

        config([
            'china_waybill.background_submission_enabled' => true,
            'hfl_erpnext_auto.china_sync_enabled' => 'true',
        ]);

        $this->assertFalse(
            ChinaWayBillSchedule::admissionEnabled()
        );

        $this->assertCount(
            0,
            $this->registeredSchedule()->events()
        );

        Http::assertNothingSent();
    }
}
