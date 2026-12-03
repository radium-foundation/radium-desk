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

        $this->assertStringContainsString('⏱ Active · ✅ Closed · ❌ Missed · 🔌 Logouts', $group);
        $this->assertStringContainsString('🥇 Kanchan — 6h 45m | ✅0 ❌2 🔌3', $group);
        $this->assertStringContainsString('🥈 Amit — 1h 1m | ✅1 ❌0 🔌0', $group);
        $this->assertStringNotContainsString('01s', $group);
        $this->assertStringContainsString('1h 01m 01s', $detail);
        $this->assertStringContainsString('Manual closed: 0', $detail);
        $this->assertStringContainsString('Agent-miss: 2 (Overdue appointment 3d: 0, Idle 7d: 0)', $detail);
        $this->assertStringContainsString('System summary', $detail);
        $this->assertStringContainsString('Unassigned missed:', $detail);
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

        $this->assertStringContainsString('🥇 Working — 1h 0m | ✅2 ❌0 🔌0', $group);
        $this->assertStringContainsString('🥈 Half Worked (Half-day) — 0h 30m | ✅1 ❌0 🔌0', $group);
        $this->assertStringContainsString('🌴 On Leave: Full Day, Half Idle (Half-day)', $group);
        $this->assertStringNotContainsString('Full Day —', $group);
        $this->assertStringNotContainsString('✅9', $group);
        $this->assertStringNotContainsString('Half Idle —', $group);
        $this->assertStringContainsString('⭐ Call Champion: Working', $group);
        $this->assertStringContainsString('📞 Calls: Working (2), Half Worked (1)', $group);
        $this->assertStringNotContainsString('Full Day (9)', $group);
    }

    public function test_no_champion_when_ranked_staff_have_no_calls_or_call_data_is_missing(): void
    {
        $report = $this->report([$this->row(1, 'Working', 60, 0, 0, 0)]);

        $withoutCalls = $this->formatter()->render($report, new AgentPerformanceGroupContext([], []));
        $unavailable = $this->formatter()->render($report, new AgentPerformanceGroupContext([], [], true));

        $this->assertStringNotContainsString('Call Champion', $withoutCalls);
        $this->assertStringNotContainsString('📞', $withoutCalls);
        $this->assertStringContainsString('🥇 Working', $unavailable);
        $this->assertStringNotContainsString('Call Champion', $unavailable);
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
        }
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

    private function row(int $id, string $name, ?int $active, int $manual, int $miss, int $logouts): AgentPerformanceStaffRow
    {
        return new AgentPerformanceStaffRow($id, $name, $active, 0, $active, $manual, $miss, 0, 0, $logouts);
    }
}
