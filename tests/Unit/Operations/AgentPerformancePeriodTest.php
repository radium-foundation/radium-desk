<?php

namespace Tests\Unit\Operations;

use App\Services\Operations\AgentPerformance\AgentPerformanceGroupFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceMessageChunker;
use App\Services\Operations\AgentPerformance\AgentPerformanceReport;
use App\Services\Operations\AgentPerformance\AgentPerformanceSessionClip;
use App\Services\Operations\AgentPerformance\AgentPerformanceStaffRow;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use App\Services\Operations\AgentPerformance\TeamCallChampionRanker;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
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

        $this->assertSame('2026-11-30 00:00:00', $window->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 23:59:59', $window->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame('<=', $window->endComparison());
        $this->assertSame(Carbon::MONDAY, $window->startsAt->dayOfWeek);
        $this->assertSame(Carbon::SUNDAY, $window->endsAt->dayOfWeek);
        $this->assertTrue($window->endsAt->gte(Carbon::parse('2026-12-06 23:59:59', 'Asia/Kolkata')));

        $moved = app(AgentPerformanceWindowResolver::class)->resolve(
            'weekly',
            null,
            Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata'),
        );
        $this->assertTrue($window->startsAt->equalTo($moved->startsAt));
        $this->assertTrue($window->endsAt->equalTo($moved->endsAt));
    }

    public function test_weekly_group_leaderboard_is_scheduled_monday_at_0930_ist(): void
    {
        Artisan::call('list');
        $events = collect(app(Schedule::class)->events());
        $weekly = $this->scheduled($events, 'operations:send-agent-performance-telegram --period=weekly');

        $this->assertSame('30 9 * * 1', $weekly->getExpression());
        $this->assertSame('Asia/Kolkata', $weekly->timezone);

        Carbon::setTestNow(Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));
        $this->assertTrue($weekly->isDue(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata'));
        $this->assertFalse($weekly->isDue(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-08 09:30:00', 'Asia/Kolkata'));
        $this->assertFalse($weekly->isDue(app()));

        $this->assertSame('30 18 * * 1-6', $this->scheduled($events, 'operations:send-agent-performance-telegram --period=daily')->getExpression());
        $this->assertSame('0 10 1 * *', $this->scheduled($events, 'operations:send-agent-performance-telegram --period=monthly')->getExpression());
        $this->assertSame('15 10 1 4 *', $this->scheduled($events, 'operations:send-agent-performance-telegram --period=fy')->getExpression());
        $this->assertSame('30 9 * * 1', $this->scheduled($events, 'operations:send-weekly-mobile-usage-telegram')->getExpression());
        $this->assertSame('50 9 * * 1-6', $this->scheduled($events, 'operations:send-daily-leave-telegram')->getExpression());
    }

    public function test_weekly_monthly_and_fy_rendering_uses_active_percent_of_shift(): void
    {
        $formatter = new AgentPerformanceGroupFormatter(
            new AgentPerformanceMessageChunker,
            new TeamCallChampionRanker,
        );
        $staff = [
            new AgentPerformanceStaffRow(1, 'Ada', 43200, 0, 43200, 0, 0, 0, 0, 9, 86400),
            new AgentPerformanceStaffRow(2, 'Bea', 10000, 0, 10000, 0, 0, 0, 0, 4, 144000),
            new AgentPerformanceStaffRow(3, 'Cara', 3600, 0, 3600, 0, 0, 0, 0, 1, 0),
        ];
        $day = Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata');

        foreach (['weekly', 'monthly', 'fy'] as $period) {
            $group = $formatter->render(new AgentPerformanceReport(
                window: new AgentPerformanceWindow(
                    period: $period,
                    label: strtoupper($period),
                    startsAt: $day->copy()->subWeek(),
                    endsAt: $day,
                    snapshotAt: $day,
                    windowKey: $period,
                    sessionsCovered: true,
                    sessionsPartial: false,
                    attributionsCovered: true,
                    attributionsPartial: false,
                ),
                staff: $staff,
                unassignedMiss: 0,
                customerInactive: 0,
                totalStaffAutoLogouts: 0,
            ));

            $this->assertSame(50, (int) round((43200 / 86400) * 100));
            $this->assertSame(7, (int) round((10000 / 144000) * 100));
            $this->assertStringContainsString("#  Name         Act       %\n1  Ada          12:00   50%\n2  Bea          2:46     7%\n3  Cara         1:00      —\n</pre>", $group);
            $this->assertStringContainsString('% Active of shift', $group);
            $this->assertStringNotContainsString('L Logouts', $group);
        }

        $daily = $formatter->render(new AgentPerformanceReport(
            window: new AgentPerformanceWindow(
                period: 'daily',
                label: 'Daily',
                startsAt: $day->copy()->subDay(),
                endsAt: $day,
                snapshotAt: $day,
                windowKey: '2026-12-07',
                sessionsCovered: true,
                sessionsPartial: false,
                attributionsCovered: true,
                attributionsPartial: false,
            ),
            staff: [new AgentPerformanceStaffRow(1, 'Ada', 3600, 0, 3600, 0, 0, 0, 0, 4, 28800)],
            unassignedMiss: 0,
            customerInactive: 0,
            totalStaffAutoLogouts: 4,
        ));
        $sunday = $formatter->render(new AgentPerformanceReport(
            window: new AgentPerformanceWindow(
                period: 'daily',
                label: 'Daily',
                startsAt: $day->copy()->subDays(2),
                endsAt: $day->copy()->subDay(),
                snapshotAt: Carbon::parse('2026-12-06 18:30:00', 'Asia/Kolkata'),
                windowKey: '2026-12-06',
                sessionsCovered: true,
                sessionsPartial: false,
                attributionsCovered: true,
                attributionsPartial: false,
            ),
            staff: [new AgentPerformanceStaffRow(1, 'Sentry', 7200, 0, 7200, 0, 0, 0, 0, 0)],
            unassignedMiss: null,
            customerInactive: null,
            totalStaffAutoLogouts: null,
        ), null, 'Sunday Duty · 6 Dec 2026');

        $this->assertStringContainsString("#  Name         Act      L\n1  Ada          1:00     4\n</pre>", $daily);
        $this->assertStringContainsString('L Logouts', $daily);
        $this->assertStringContainsString("#  Name         Act      L\n1  Sentry       2:00     0\n</pre>", $sunday);
        $this->assertStringContainsString('L Logouts', $sunday);
        $this->assertStringNotContainsString('% Active of shift', $daily);
        $this->assertStringNotContainsString('% Active of shift', $sunday);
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

    /**
     * @param  Collection<int, Event>  $events
     */
    private function scheduled($events, string $command): Event
    {
        $event = $events->first(
            fn (Event $event): bool => str_contains((string) $event->command, $command),
        );
        $this->assertInstanceOf(Event::class, $event);

        return $event;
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
