<?php

namespace Tests\Unit\Operations;

use App\Data\TeamActivityCallMetrics;
use App\Services\Operations\AgentPerformance\AgentPerformanceStaffRow;
use App\Services\Operations\AgentPerformance\TeamCallChampionRanker;
use PHPUnit\Framework\TestCase;

class TeamCallChampionRankerTest extends TestCase
{
    public function test_higher_calls_then_talk_time_then_lower_disconnect_rate_and_count(): void
    {
        $moreCalls = $this->row(1, 'Cy');
        $moreTalk = $this->row(2, 'Bea');
        $lowerRate = $this->row(3, 'Ada');
        $higherRate = $this->row(4, 'Dee');

        $ranked = (new TeamCallChampionRanker)->ranked(
            [$higherRate, $moreTalk, $moreCalls, $lowerRate],
            [
                1 => $this->metrics(5, 10, 4),
                2 => $this->metrics(2, 500, 1),
                3 => $this->metrics(2, 100, 0),
                4 => $this->metrics(2, 100, 1),
            ],
            [1, 2, 3, 4],
        );

        $this->assertSame(['Cy', 'Bea', 'Ada', 'Dee'], array_column($ranked, 'name'));
    }

    public function test_equal_rate_uses_lower_disconnect_count_then_name_and_id(): void
    {
        $later = $this->row(8, 'Zoe');
        $earlier = $this->row(3, 'Zoe');
        $fewerDisconnects = $this->row(5, 'Bea');

        $ranked = (new TeamCallChampionRanker)->ranked(
            [$later, $fewerDisconnects, $earlier],
            [
                8 => $this->metrics(4, 100, 2),
                3 => $this->metrics(4, 100, 2),
                5 => $this->metrics(4, 100, 1),
            ],
            [8, 3, 5],
        );

        $this->assertSame([5, 3, 8], array_column($ranked, 'userId'));
    }

    public function test_zero_call_staff_are_excluded_and_nobody_is_champion(): void
    {
        $ranked = (new TeamCallChampionRanker)->ranked(
            [$this->row(1, 'Ada')],
            [1 => $this->metrics(0, 0, 0)],
            [1],
        );

        $this->assertSame([], $ranked);
    }

    public function test_staff_outside_the_ranked_leaderboard_are_excluded(): void
    {
        $ranked = (new TeamCallChampionRanker)->ranked(
            [$this->row(1, 'Ada'), $this->row(2, 'Bea')],
            [
                1 => $this->metrics(4, 10, 0),
                2 => $this->metrics(9, 10, 0),
            ],
            [1],
        );

        $this->assertSame(['Ada'], array_column($ranked, 'name'));
    }

    private function row(int $id, string $name): AgentPerformanceStaffRow
    {
        return new AgentPerformanceStaffRow($id, $name, 60, 0, 60, 0, 0, 0, 0, 0);
    }

    private function metrics(int $calls, int $talk, int $disconnects): TeamActivityCallMetrics
    {
        return new TeamActivityCallMetrics($calls, $calls, $disconnects, $talk, $talk.'s');
    }
}
