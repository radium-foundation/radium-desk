<?php

namespace Tests\Unit\Operations;

use App\Data\TeamActivityCallMetrics;
use App\Enums\LeaveDuration;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupContext;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceMessageChunker;
use App\Services\Operations\AgentPerformance\AgentPerformanceReport;
use App\Services\Operations\AgentPerformance\AgentPerformanceStaffRow;
use App\Services\Operations\AgentPerformance\AgentPerformanceSuperAdminFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\AgentPerformance\TeamCallChampionRanker;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class GroupLeaderboardFormatterTest extends TestCase
{
    public function test_compact_lines_omit_seconds_and_keep_super_admin_detail(): void
    {
        $report = $this->report([
            $this->row(1, 'Kanchan', 6 * 3600 + 45 * 60 + 40, 0, 2, 3),
            $this->row(2, 'Amit', 3661, 1, 0, 0),
        ]);

        $group = $this->formatter()->render($report);
        $detail = (new AgentPerformanceSuperAdminFormatter(new AgentPerformanceMessageChunker))->render($report);

        $this->assertStringContainsString("Daily · 3 Dec · 18:30 IST\n\n<pre>\n", $group);
        $this->assertStringContainsString("#  Name         Act      L\n1  Kanchan      6:45     3\n2  Amit         1:01     0\n</pre>", $group);
        $this->assertStringContainsString('L Logouts', $group);
        $this->assertStringNotContainsString('C Closed', $group);
        $this->assertStringNotContainsString('M Missed', $group);
        $this->assertStringNotContainsString('01s', $group);
        $this->assertStringNotContainsString('parse_mode', $group);
        $this->assertStringContainsString('Daily · 3 Dec · 18:30 IST', $detail);
        $this->assertStringContainsString('1  Kanchan', $detail);
        $this->assertStringContainsString('6:45', $detail);
        $this->assertStringContainsString('System: 1 unassigned', $detail);
        $this->assertStringContainsString('auto-close', $detail);
        $this->assertStringContainsString('L Logouts · C Manual closed · M Agent-miss', $detail);
        $this->assertStringNotContainsString('Overdue appointment 3d:', $detail);
        $this->assertStringContainsString('#  Name', $detail);
        $this->assertStringContainsString('Act', $detail);
        $this->assertStringNotContainsString('Idle', $detail);
    }

    public function test_sunday_duty_title_keeps_the_compact_board_and_omits_absence_lines(): void
    {
        $report = $this->report([
            $this->row(1, 'Sentry', 7200, 0, 0, 0),
            $this->row(2, 'IdleIn', 0, 0, 0, 0),
        ]);

        $group = $this->formatter()->render($report, null, 'Sunday Duty · 6 Dec 2026');

        $this->assertStringContainsString("Sunday Duty · 6 Dec 2026\n\n<pre>\n", $group);
        $this->assertStringContainsString("#  Name         Act      L\n1  Sentry       2:00     0\n2  IdleIn       0:00     0\n</pre>", $group);
        $this->assertStringContainsString('L Logouts', $group);
        $this->assertStringNotContainsString('Leave:', $group);
        $this->assertStringNotContainsString('Not logged in:', $group);
        $this->assertStringNotContainsString('Daily ·', $group);
        $this->assertStringNotContainsString('★ Calls:', $group);

        preg_match('/<pre>\n(.*)\n<\/pre>/s', $group, $matches);
        $this->assertArrayHasKey(1, $matches);

        foreach (explode("\n", $matches[1]) as $line) {
            $this->assertLessThanOrEqual(27, mb_strlen($line), $line);
            $this->assertMatchesRegularExpression('/\S/', $line);
        }
    }

    public function test_sunday_duty_qualification_drops_sub_minute_zero_action_rows(): void
    {
        $genuine = $this->row(1, 'Sentry', 7200, 0, 0, 0);
        $actionOnly = $this->row(2, 'Closer', 0, 1, 0, 0);
        $minute = $this->row(3, 'Minute', 60, 0, 0, 0);
        $glance = $this->row(4, 'Glance', 20, 0, 0, 0);
        $idle = new AgentPerformanceStaffRow(5, 'IdleIn', 0, 600, 600, 0, 0, 0, 0, 0);
        $off = $this->row(6, 'OffDuty', 0, 0, 0, 0);
        $report = $this->report([$genuine, $actionOnly, $minute, $glance, $idle, $off]);
        $kept = array_values(array_filter(
            $report->staff,
            fn (AgentPerformanceStaffRow $row): bool => $row->qualifiesForSundayDuty(),
        ));

        $this->assertTrue($genuine->qualifiesForSundayDuty());
        $this->assertTrue($actionOnly->qualifiesForSundayDuty());
        $this->assertTrue($minute->qualifiesForSundayDuty());
        $this->assertFalse($glance->qualifiesForSundayDuty());
        $this->assertFalse($idle->qualifiesForSundayDuty());
        $this->assertFalse($off->qualifiesForSundayDuty());
        $this->assertSame(
            ['Sentry', 'Closer', 'Minute'],
            array_map(fn (AgentPerformanceStaffRow $row): string => $row->name, $kept),
        );
    }

    public function test_super_admin_compact_leave_line_omits_full_day_login_hours(): void
    {
        $report = $this->report([
            $this->row(1, 'Kanchan', 6 * 3600, 0, 0, 0),
        ]);
        $context = new AgentPerformanceGroupContext([1 => LeaveDuration::FullDay], []);

        $detail = (new AgentPerformanceSuperAdminFormatter(new AgentPerformanceMessageChunker))
            ->render($report, $context);

        $this->assertStringContainsString('Leave: Kanchan', $detail);
        $this->assertStringNotContainsString('Full Day ·', $detail);
        $this->assertStringNotContainsString('login)', $detail);
    }

    public function test_full_day_leave_is_unranked_and_half_day_follows_the_documented_policy(): void
    {
        $report = $this->report([
            $this->row(1, 'Working', 3600, 2, 0, 0),
            $this->row(2, 'Full Day', 7200, 9, 9, 9),
            $this->row(3, 'Half Worked', 1800, 1, 0, 0),
            $this->row(4, 'Half Idle', 0, 4, 4, 4),
        ]);
        $context = new AgentPerformanceGroupContext([
            2 => LeaveDuration::FullDay,
            3 => LeaveDuration::HalfDay,
            4 => LeaveDuration::HalfDay,
        ], [
            1 => new TeamActivityCallMetrics(2, 2, 0, 100, '100s'),
            2 => new TeamActivityCallMetrics(9, 9, 0, 900, '900s'),
            3 => new TeamActivityCallMetrics(1, 1, 0, 10, '10s'),
        ]);

        $group = $this->formatter()->render($report, $context);

        $this->assertStringContainsString('1  Working      1:00     0', $group);
        $this->assertStringContainsString('2  Half W       0:30     0', $group);
        $this->assertStringContainsString('Leave: Full, Half I', $group);
        $this->assertStringNotContainsString('Full          ', $group);
        $this->assertStringNotContainsString('  9 ', $group);
        $this->assertStringNotContainsString('Half I       ', $group);
        $this->assertStringContainsString('★ Calls: Working (2), Half W (1)', $group);
        $this->assertStringNotContainsString('Full Day (9)', $group);
        $this->assertStringNotContainsString('Absent', $group);
    }

    public function test_no_champion_when_ranked_staff_have_no_calls_or_call_data_is_missing(): void
    {
        $report = $this->report([$this->row(1, 'Working', 60, 0, 0, 0)]);

        $withoutCalls = $this->formatter()->render($report, new AgentPerformanceGroupContext([], []));
        $unavailable = $this->formatter()->render($report, new AgentPerformanceGroupContext([], [], true));

        $this->assertStringNotContainsString('★ Calls:', $withoutCalls);
        $this->assertStringContainsString('1  Working      0:01     0', $unavailable);
        $this->assertStringNotContainsString('★ Calls:', $unavailable);
    }

    public function test_long_leaderboard_is_chunked_at_the_telegram_limit(): void
    {
        $staff = [];

        for ($id = 1; $id <= 200; $id++) {
            $staff[] = $this->row($id, 'Agent '.$id, 3600 - $id, 0, 0, 0);
        }

        $chunks = $this->formatter()->chunks($this->report($staff));

        $this->assertGreaterThan(1, count($chunks));

        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(4096, mb_strlen($chunk));
            $this->assertSame(substr_count($chunk, '<pre>'), substr_count($chunk, '</pre>'));
            $this->assertSame(1, substr_count($chunk, '<pre>'));
            $this->assertStringContainsString('L Logouts', $chunk);
            $this->assertStringNotContainsString('C Closed', $chunk);
            $this->assertStringNotContainsString('M Missed', $chunk);
        }
    }

    public function test_leaderboard_lines_use_hour_minute_duration_and_stay_within_27_characters(): void
    {
        $report = $this->report([
            $this->row(1, 'Dayshift', 8 * 3600 + 40 * 60, 9, 8, 1),
            $this->row(2, 'Longweek', 120 * 3600 + 5 * 60, 4, 3, 9),
            $this->row(4, 'Abcdefghijklm', 60, 0, 0, 0),
        ]);

        $group = $this->formatter()->render($report);
        $missing = $this->formatter()->render($this->report([
            $this->row(1, 'Unknown', null, 0, 0, 0),
        ]));

        $this->assertStringContainsString('1  Dayshift     8:40     1', $group);
        $this->assertStringContainsString('2  Longweek     120:05   9', $group);
        $this->assertStringContainsString('3  Abcdefghijkl 0:01     0', $group);
        $this->assertStringContainsString('1  Unknown      —        0', $missing);
        $this->assertStringContainsString('L Logouts', $group);
        $this->assertStringNotContainsString('8h40', $group);
        $this->assertStringNotContainsString('120h05', $group);
        $this->assertDoesNotMatchRegularExpression('/\d+h\d+/', $group);

        foreach ([$group, $missing] as $rendered) {
            preg_match('/<pre>\n(.*)\n<\/pre>/s', $rendered, $matches);
            $this->assertArrayHasKey(1, $matches);

            foreach (explode("\n", $matches[1]) as $line) {
                $this->assertLessThanOrEqual(27, mb_strlen($line), $line);
            }
        }
    }

    public function test_shared_first_names_gain_a_last_initial_and_longer_collisions_stay_unique(): void
    {
        $report = $this->report([
            $this->row(1, 'Kanchan Rao', 7200, 0, 0, 0),
            $this->row(2, 'Kanchan Roy', 3600, 0, 0, 0),
            $this->row(3, 'Amit', 1800, 0, 0, 0),
        ]);

        $group = $this->formatter()->render($report);

        $this->assertStringContainsString('Kanchan Ra', $group);
        $this->assertStringContainsString('Kanchan Ro', $group);
        $this->assertStringContainsString('Amit        ', $group);

        $stillShared = $this->formatter()->render($this->report([
            $this->row(8, 'Ann Lee', 100, 0, 0, 0),
            $this->row(9, 'Ann Lee', 50, 0, 0, 0),
        ]));

        $this->assertStringContainsString('Ann #8', $stillShared);
        $this->assertStringContainsString('Ann #9', $stillShared);
    }

    public function test_dynamic_names_are_html_escaped_after_padding(): void
    {
        $group = $this->formatter()->render($this->report([
            $this->row(1, 'A&<B>', 60, 0, 0, 0),
        ]));

        $this->assertStringContainsString('A&amp;&lt;B&gt;', $group);
        $this->assertStringNotContainsString('A&<B>', $group);
    }

    public function test_not_logged_in_is_separate_from_approved_leave(): void
    {
        $report = $this->report([
            $this->row(1, 'Working', 3600, 1, 0, 0),
            $this->row(2, 'Away', 0, 0, 0, 0),
            $this->row(3, 'Missing', 0, 0, 0, 0),
        ]);
        $context = new AgentPerformanceGroupContext(
            [2 => LeaveDuration::FullDay],
            [],
            false,
            [1],
        );

        $group = $this->formatter()->render($report, $context);

        $this->assertStringContainsString('Leave: Away', $group);
        $this->assertStringContainsString('Not logged in: Missing', $group);
        $this->assertStringNotContainsString('Absent', $group);
        $this->assertStringNotContainsString('Away         ', $group);
        $this->assertStringNotContainsString('Missing      ', $group);
    }

    public function test_pending_rejected_and_cancelled_leave_is_not_listed_as_leave(): void
    {
        $group = $this->formatter()->render(
            $this->report([$this->row(1, 'Still Working', 3600, 0, 0, 0)]),
            new AgentPerformanceGroupContext([], [], false, [1]),
        );

        $this->assertStringContainsString('Leave: —', $group);
        $this->assertStringContainsString('Not logged in: —', $group);
        $this->assertStringContainsString('1  Still        1:00     0', $group);
    }

    public function test_weekly_group_message_has_no_daily_leave_or_call_lines(): void
    {
        $day = Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata');
        $report = new AgentPerformanceReport(
            window: new AgentPerformanceWindow(
                period: 'weekly',
                label: 'Weekly · 1 Dec – 7 Dec 2026',
                startsAt: $day->copy()->startOfWeek(),
                endsAt: $day,
                snapshotAt: $day,
                windowKey: '2026-W49',
                sessionsCovered: true,
                sessionsPartial: false,
                attributionsCovered: true,
                attributionsPartial: false,
            ),
            staff: [$this->row(1, 'Weekly', 3600, 0, 0, 0)],
            unassignedMiss: 0,
            customerInactive: 0,
            totalStaffAutoLogouts: 0,
        );

        $group = $this->formatter()->render($report);

        $this->assertStringContainsString('Weekly', $group);
        $this->assertStringContainsString('#  Name         Act       %', $group);
        $this->assertStringContainsString('% Active of shift', $group);
        $this->assertStringNotContainsString('L Logouts', $group);
        $this->assertStringNotContainsString('Leave:', $group);
        $this->assertStringNotContainsString('Not logged in:', $group);
        $this->assertStringNotContainsString('★ Calls:', $group);
    }

    public function test_weekly_monthly_and_fy_boards_show_active_percent_of_shift(): void
    {
        $staff = [
            $this->row(1, 'Ada', 43200, 0, 0, 9, 86400),
            $this->row(2, 'Bea', 10000, 0, 0, 4, 144000),
            $this->row(3, 'Cara', 3600, 0, 0, 1, 0),
            $this->row(4, 'Dee', null, 0, 0, 0, 28800),
            $this->row(5, 'Eve', 2, 0, 0, 0, 3),
        ];

        foreach ([
            'weekly' => 'Weekly · 30 Nov–6 Dec 2026',
            'monthly' => 'Monthly · November 2026',
            'fy' => 'FY 2026-27',
        ] as $period => $label) {
            $group = $this->formatter()->render($this->periodReport($period, $label, $staff));

            $this->assertStringContainsString($label, $group);
            $this->assertStringContainsString("#  Name         Act       %\n1  Ada          12:00   50%\n2  Bea          2:46     7%\n3  Cara         1:00      —\n4  Dee          —         —\n5  Eve          0:00    67%\n</pre>", $group);
            $this->assertStringContainsString('% Active of shift', $group);
            $this->assertStringNotContainsString('L Logouts', $group);
            $this->assertStringNotContainsString('Act      L', $group);

            preg_match('/<pre>\n(.*)\n<\/pre>/s', $group, $matches);
            $this->assertArrayHasKey(1, $matches);

            foreach (explode("\n", $matches[1]) as $line) {
                $this->assertLessThanOrEqual(27, mb_strlen($line), $line);
            }
        }
    }

    public function test_daily_board_keeps_logouts_when_scheduled_seconds_are_present(): void
    {
        $group = $this->formatter()->render($this->report([
            $this->row(1, 'Ada', 3600, 0, 0, 4, 28800),
        ]));

        $this->assertStringContainsString("#  Name         Act      L\n1  Ada          1:00     4\n</pre>", $group);
        $this->assertStringContainsString('L Logouts', $group);
        $this->assertStringNotContainsString('% Active of shift', $group);
        $this->assertStringNotContainsString('50%', $group);
    }

    public function test_percent_board_chunks_repeat_the_active_percent_legend(): void
    {
        $staff = [];

        for ($id = 1; $id <= 200; $id++) {
            $staff[] = $this->row($id, 'Agent '.$id, 3600 - $id, 0, 0, 0, 28800);
        }

        $chunks = $this->formatter()->chunks($this->periodReport('weekly', 'Weekly · 30 Nov–6 Dec 2026', $staff));

        $this->assertGreaterThan(1, count($chunks));

        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(4096, mb_strlen($chunk));
            $this->assertStringContainsString('#  Name         Act       %', $chunk);
            $this->assertStringContainsString('% Active of shift', $chunk);
            $this->assertStringNotContainsString('L Logouts', $chunk);
        }
    }

    public function test_an_oversized_table_fails_closed_instead_of_splitting_a_pre_block(): void
    {
        $formatter = $this->formatter();
        $chunks = $formatter->chunks($this->report([$this->row(1, 'Kanchan', 60, 0, 0, 0)]), null, 40);

        $this->assertSame([], $chunks);
        $this->assertNotNull($formatter->chunkError);
    }

    public function test_plain_text_chunking_is_unchanged(): void
    {
        $plain = str_repeat("line\n", 2000);
        $formatter = $this->formatter();

        $this->assertSame(
            (new AgentPerformanceMessageChunker)->chunk($plain),
            $formatter->chunkPlain($plain),
        );
        $this->assertStringNotContainsString('<pre>', $formatter->chunkPlain($plain)[0]);
    }

    private function formatter(): AgentPerformanceGroupFormatter
    {
        return new AgentPerformanceGroupFormatter(
            new AgentPerformanceMessageChunker,
            new TeamCallChampionRanker,
        );
    }

    /**
     * @param  list<AgentPerformanceStaffRow>  $staff
     */
    private function report(array $staff): AgentPerformanceReport
    {
        $day = Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata');

        return new AgentPerformanceReport(
            window: new AgentPerformanceWindow(
                period: 'daily',
                label: 'Daily · 3 Dec 2026',
                startsAt: $day->copy()->startOfDay(),
                endsAt: $day,
                snapshotAt: $day,
                windowKey: '2026-12-03',
                sessionsCovered: true,
                sessionsPartial: false,
                attributionsCovered: true,
                attributionsPartial: false,
            ),
            staff: $staff,
            unassignedMiss: 1,
            customerInactive: 2,
            totalStaffAutoLogouts: 3,
        );
    }

    /**
     * @param  list<AgentPerformanceStaffRow>  $staff
     */
    private function periodReport(string $period, string $label, array $staff): AgentPerformanceReport
    {
        $day = Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata');

        return new AgentPerformanceReport(
            window: new AgentPerformanceWindow(
                period: $period,
                label: $label,
                startsAt: $day->copy()->subWeek()->startOfDay(),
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
        );
    }

    private function row(int $id, string $name, ?int $active, int $manual, int $miss, int $logouts, ?int $scheduledShiftSeconds = null): AgentPerformanceStaffRow
    {
        return new AgentPerformanceStaffRow($id, $name, $active, 0, $active, $manual, $miss, 0, 0, $logouts, $scheduledShiftSeconds);
    }
}
