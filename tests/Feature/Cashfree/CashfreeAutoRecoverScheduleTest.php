<?php

namespace Tests\Feature\Cashfree;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class CashfreeAutoRecoverScheduleTest extends TestCase
{
    private const TIMEZONE = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('schedule:list')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_registers_business_hours_and_off_hours_schedule_bands(): void
    {
        $business = $this->findNamedEvent('cashfree:auto-recover-missing:business-hours');
        $offHours = $this->findNamedEvent('cashfree:auto-recover-missing:off-hours');

        $this->assertSame('7-59/10 8-18 * * *', $business->getExpression());
        $this->assertSame('7 19-23,0-7 * * *', $offHours->getExpression());
        $this->assertSame(self::TIMEZONE, $business->timezone);
        $this->assertSame(self::TIMEZONE, $offHours->timezone);
        $this->assertTrue($business->withoutOverlapping);
        $this->assertTrue($offHours->withoutOverlapping);
    }

    public function test_business_hours_band_runs_every_ten_minutes_between_eight_am_and_six_fifty_nine_pm_ist(): void
    {
        $expression = $this->findNamedEvent('cashfree:auto-recover-missing:business-hours')->getExpression();
        $cron = new CronExpression($expression);
        $tz = new DateTimeZone(self::TIMEZONE);

        foreach ([10, 14, 18] as $hour) {
            $this->assertSame(
                [7, 17, 27, 37, 47, 57],
                $this->dueMinutesForHour($cron, $hour, $tz),
                "Unexpected business-hours minutes for hour {$hour} IST",
            );
        }

        foreach ([7, 19, 23, 3] as $hour) {
            $this->assertSame([], $this->dueMinutesForHour($cron, $hour, $tz));
        }
    }

    public function test_off_hours_band_runs_hourly_at_seven_past_between_seven_pm_and_seven_fifty_nine_am_ist(): void
    {
        $expression = $this->findNamedEvent('cashfree:auto-recover-missing:off-hours')->getExpression();
        $cron = new CronExpression($expression);
        $tz = new DateTimeZone(self::TIMEZONE);

        foreach ([19, 22, 0, 7] as $hour) {
            $this->assertSame([7], $this->dueMinutesForHour($cron, $hour, $tz), "Hour {$hour} IST");
        }

        foreach ([8, 12, 18] as $hour) {
            $this->assertSame([], $this->dueMinutesForHour($cron, $hour, $tz));
        }
    }

    public function test_schedule_bands_respect_enabled_config_via_when_filter(): void
    {
        config(['cashfree.auto_recover.enabled' => true]);
        $events = $this->autoRecoverEvents();
        foreach ($events as $event) {
            $this->assertTrue($event->filtersPass($this->app));
        }

        config(['cashfree.auto_recover.enabled' => false]);
        foreach ($events as $event) {
            $this->assertFalse($event->filtersPass($this->app));
        }
    }

    public function test_business_band_is_due_at_noon_ist_and_off_band_is_not(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-21 12:17:00', self::TIMEZONE));

        $business = $this->findNamedEvent('cashfree:auto-recover-missing:business-hours');
        $offHours = $this->findNamedEvent('cashfree:auto-recover-missing:off-hours');

        $this->assertTrue($business->isDue($this->app));
        $this->assertFalse($offHours->isDue($this->app));
    }

    public function test_off_band_is_due_at_seven_seven_pm_ist_and_business_band_is_not(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-21 19:07:00', self::TIMEZONE));

        $business = $this->findNamedEvent('cashfree:auto-recover-missing:business-hours');
        $offHours = $this->findNamedEvent('cashfree:auto-recover-missing:off-hours');

        $this->assertFalse($business->isDue($this->app));
        $this->assertTrue($offHours->isDue($this->app));
    }

    /**
     * @return list<int>
     */
    private function dueMinutesForHour(CronExpression $cron, int $hour, DateTimeZone $timezone): array
    {
        $minutes = [];

        for ($minute = 0; $minute < 60; $minute++) {
            $at = new DateTimeImmutable(sprintf('2026-08-21 %02d:%02d:00', $hour, $minute), $timezone);
            if ($cron->isDue($at)) {
                $minutes[] = $minute;
            }
        }

        return $minutes;
    }

    /**
     * @return Collection<int, Event>
     */
    private function autoRecoverEvents(): Collection
    {
        return collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) ($event->command ?? ''), 'cashfree:auto-recover-missing'))
            ->values();
    }

    private function findNamedEvent(string $name): Event
    {
        $event = collect(app(Schedule::class)->events())->first(
            fn (Event $event): bool => ($event->description ?? '') === $name,
        );

        $this->assertNotNull($event, "Scheduled event not found: {$name}");

        return $event;
    }
}
