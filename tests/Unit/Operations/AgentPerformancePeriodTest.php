<?php

namespace Tests\Unit\Operations;

use App\Services\Operations\AgentPerformance\AgentPerformanceMessageChunker;
use App\Services\Operations\AgentPerformance\AgentPerformanceSessionClip;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AgentPerformancePeriodTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_live_daily_window_is_the_trailing_24_hours(): void
    {
        $now = Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata');
        $window = app(AgentPerformanceWindowResolver::class)->resolve('daily', null, $now);

        $this->assertSame('Asia/Kolkata', $window->startsAt->timezoneName);
        $this->assertSame('2026-12-02 18:30:00', $window->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 18:30:00', $window->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03', $window->windowKey);
        $this->assertSame('<', $window->endComparison());
        $this->assertSame('2026-12-02 13:00', $window->startsAt->copy()->utc()->format('Y-m-d H:i'));

        $midday = app(AgentPerformanceWindowResolver::class)->resolve(
            'daily',
            null,
            Carbon::parse('2026-12-03 10:15:00', 'Asia/Kolkata'),
        );
        $this->assertSame('2026-12-02 10:15:00', $midday->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 10:15:00', $midday->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03', $midday->windowKey);
    }

    public function test_explicit_daily_date_is_the_1830_business_day_and_lines_up_with_an_on_time_live_run(): void
    {
        $window = app(AgentPerformanceWindowResolver::class)->resolve('daily', '2026-12-03');
        $live = app(AgentPerformanceWindowResolver::class)->resolve(
            'daily',
            null,
            Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
        );
        $next = app(AgentPerformanceWindowResolver::class)->resolve('daily', '2026-12-04');

        $this->assertSame('2026-12-02 18:30:00', $window->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 18:30:00', $window->endsAt->format('Y-m-d H:i:s'));
        $this->assertTrue($window->endsAt->equalTo($window->snapshotAt));
        $this->assertTrue($window->startsAt->equalTo($live->startsAt));
        $this->assertTrue($window->endsAt->equalTo($live->endsAt));
        $this->assertTrue($window->endsAt->equalTo($next->startsAt));
        $this->assertSame('2026-12-03', $window->windowKey);
        $this->assertSame('2026-12-04', $next->windowKey);
    }

    public function test_monday_sunday_duty_window_meets_the_monday_board_without_overlap(): void
    {
        $resolver = app(AgentPerformanceWindowResolver::class);
        $monday = $resolver->resolve('daily', null, Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        $sunday = $resolver->sundayDutyWindow($monday);

        $this->assertNotNull($sunday);
        $this->assertSame('daily', $sunday->period);
        $this->assertSame('2026-12-06', $sunday->windowKey);
        $this->assertSame('2026-12-05 18:30:00', $sunday->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 18:30:00', $sunday->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 18:30:00', $monday->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 18:30:00', $monday->endsAt->format('Y-m-d H:i:s'));
        $this->assertTrue($sunday->endsAt->equalTo($monday->startsAt));
        $this->assertSame('<', $sunday->endComparison());
        $this->assertSame('<', $monday->endComparison());
        $this->assertSame(Carbon::SUNDAY, $sunday->snapshotAt->dayOfWeek);
        $this->assertSame(Carbon::MONDAY, $monday->snapshotAt->dayOfWeek);

        $tuesday = $resolver->resolve('daily', null, Carbon::parse('2026-12-08 18:30:00', 'Asia/Kolkata'));
        $saturday = $resolver->resolve('daily', null, Carbon::parse('2026-12-12 18:30:00', 'Asia/Kolkata'));
        $weekly = $resolver->resolve('weekly', null, Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));

        $this->assertNull($resolver->sundayDutyWindow($tuesday));
        $this->assertNull($resolver->sundayDutyWindow($saturday));
        $this->assertNull($resolver->sundayDutyWindow($weekly));
    }

    public function test_weekly_window_is_the_previous_monday_through_sunday(): void
    {
        $window = app(AgentPerformanceWindowResolver::class)->resolve(
            'weekly',
            null,
            Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'),
        );

        $this->assertSame('2026-11-30', $window->startsAt->toDateString());
        $this->assertSame('2026-12-06 23:59:59', $window->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame('<=', $window->endComparison());
        $this->assertSame(Carbon::MONDAY, $window->startsAt->dayOfWeek);
        $this->assertSame(Carbon::SUNDAY, $window->endsAt->dayOfWeek);
    }

    public function test_weekly_window_crosses_the_year_boundary(): void
    {
        $window = app(AgentPerformanceWindowResolver::class)->resolve('weekly', '2027-01-04');

        $this->assertSame('2026-12-28', $window->startsAt->toDateString());
        $this->assertSame('2027-01-03', $window->endsAt->toDateString());
    }

    public function test_monthly_window_is_the_previous_calendar_month(): void
    {
        $december = app(AgentPerformanceWindowResolver::class)->resolve('monthly', '2026-12-01');
        $this->assertSame('2026-11-01 00:00:00', $december->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 23:59:59', $december->endsAt->format('Y-m-d H:i:s'));

        $midMonth = app(AgentPerformanceWindowResolver::class)->resolve('monthly', '2026-11-30');
        $this->assertSame('2026-10-01', $midMonth->startsAt->toDateString());
        $this->assertSame('2026-10-31', $midMonth->endsAt->toDateString());
    }

    public function test_financial_year_is_previous_april_through_march_and_includes_leap_day(): void
    {
        $window = app(AgentPerformanceWindowResolver::class)->resolve('fy', '2027-04-01');

        $this->assertSame('FY 2026-27', $window->label);
        $this->assertSame('2026-04-01 00:00:00', $window->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-31 23:59:59', $window->endsAt->format('Y-m-d H:i:s'));

        $leap = app(AgentPerformanceWindowResolver::class)->resolve('fy', '2024-04-01');
        $this->assertSame('FY 2023-24', $leap->label);
        $this->assertTrue(Carbon::parse('2024-02-29 12:00:00', 'Asia/Kolkata')->betweenIncluded($leap->startsAt, $leap->endsAt));
        $this->assertFalse(Carbon::parse('2024-04-01 00:00:00', 'Asia/Kolkata')->betweenIncluded($leap->startsAt, $leap->endsAt));
    }

    public function test_open_session_at_1830_is_clipped_without_using_a_future_logout(): void
    {
        $snapshot = Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata');
        $clipped = app(AgentPerformanceSessionClip::class)->clip(
            loginAt: Carbon::parse('2026-12-03 10:00:00', 'Asia/Kolkata'),
            logoutAt: null,
            windowStart: $snapshot->copy()->startOfDay(),
            windowEnd: $snapshot,
            snapshotAt: $snapshot,
            storedActiveSeconds: 3600,
            storedIdleSeconds: 600,
        );

        $this->assertSame(3600, $clipped['active']);
        $this->assertSame(600, $clipped['idle']);
        $this->assertSame(8 * 3600 + 30 * 60, $clipped['online']);
    }

    public function test_session_crossing_midnight_is_scaled_to_the_overlap(): void
    {
        $clipped = app(AgentPerformanceSessionClip::class)->clip(
            loginAt: Carbon::parse('2026-12-02 23:00:00', 'Asia/Kolkata'),
            logoutAt: Carbon::parse('2026-12-03 01:00:00', 'Asia/Kolkata'),
            windowStart: Carbon::parse('2026-12-03 00:00:00', 'Asia/Kolkata'),
            windowEnd: Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
            snapshotAt: Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
            storedActiveSeconds: 4000,
            storedIdleSeconds: 2000,
        );

        $this->assertSame(3600, $clipped['online']);
        $this->assertSame(2000, $clipped['active']);
        $this->assertSame(1000, $clipped['idle']);
    }

    public function test_session_crossing_midnight_inside_the_1830_window_is_kept_whole(): void
    {
        $clipped = app(AgentPerformanceSessionClip::class)->clip(
            loginAt: Carbon::parse('2026-12-02 19:00:00', 'Asia/Kolkata'),
            logoutAt: Carbon::parse('2026-12-03 02:00:00', 'Asia/Kolkata'),
            windowStart: Carbon::parse('2026-12-02 18:30:00', 'Asia/Kolkata'),
            windowEnd: Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
            snapshotAt: Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
            storedActiveSeconds: 7 * 3600,
            storedIdleSeconds: 0,
        );

        $this->assertSame(7 * 3600, $clipped['online']);
        $this->assertSame(7 * 3600, $clipped['active']);
        $this->assertSame(0, $clipped['idle']);
    }

    public function test_chunker_preserves_every_character_and_stays_under_the_limit(): void
    {
        $chunker = new AgentPerformanceMessageChunker;
        $line = str_repeat('A', 10);
        $message = implode("\n", array_fill(0, 20, $line));
        $chunks = $chunker->chunk($message, 25);

        $this->assertGreaterThan(1, count($chunks));

        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(25, mb_strlen($chunk));
        }

        $this->assertSame($message, implode("\n", $chunks));

        $long = str_repeat('B', 50);
        $pieces = $chunker->chunk($long, 20);
        $this->assertSame($long, implode('', $pieces));
        $this->assertTrue(collect($pieces)->every(fn (string $piece): bool => mb_strlen($piece) <= 20));
    }

    public function test_coverage_flags_distinguish_missing_and_partial_telemetry(): void
    {
        $before = AgentPerformanceWindow::describeCoverage(
            Carbon::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            Carbon::parse('2026-06-30 23:59:59', 'Asia/Kolkata'),
            AgentPerformanceWindow::SESSIONS_AVAILABLE_FROM,
        );
        $partial = AgentPerformanceWindow::describeCoverage(
            Carbon::parse('2026-06-29 00:00:00', 'Asia/Kolkata'),
            Carbon::parse('2026-07-05 23:59:59', 'Asia/Kolkata'),
            AgentPerformanceWindow::SESSIONS_AVAILABLE_FROM,
        );

        $this->assertFalse($before['covered']);
        $this->assertTrue($partial['covered']);
        $this->assertTrue($partial['partial']);
    }
}
