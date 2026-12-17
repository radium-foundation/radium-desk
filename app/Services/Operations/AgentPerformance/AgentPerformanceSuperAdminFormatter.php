<?php

namespace App\Services\Operations\AgentPerformance;

final class AgentPerformanceSuperAdminFormatter
{
    public function __construct(
        private readonly AgentPerformanceMessageChunker $chunker,
    ) {}

    /**
     * @return list<string>
     */
    public function chunks(AgentPerformanceReport $report): array
    {
        return $this->chunker->chunk($this->render($report));
    }

    public function render(AgentPerformanceReport $report): string
    {
        if ($this->ownerCompactMode($report)) {
            return $this->renderCompact($report);
        }

        return $this->renderFull($report);
    }

    private function ownerCompactMode(AgentPerformanceReport $report): bool
    {
        if (! in_array($report->window->period, ['daily', 'weekly'], true)) {
            return false;
        }

        try {
            if (! function_exists('app') || ! app()->bound('config')) {
                return true;
            }
        } catch (\Throwable) {
            return true;
        }

        return (bool) config('agent_performance_telegram.owner_compact_mode', false);
    }

    private function renderCompact(AgentPerformanceReport $report): string
    {
        $lines = [
            'Agent performance — '.$report->window->label,
            'Snapshot: '.$report->snapshotLabel(),
            '',
            sprintf(
                'Team: active %s, manual closes %s, agent-misses %s',
                AgentPerformanceDuration::format($this->sumMeasured($report->staff, 'activeSeconds')),
                $this->count($this->sumMeasured($report->staff, 'manualClosed')),
                $this->count($this->sumMeasured($report->staff, 'agentMissTotal')),
            ),
            '',
            'Top 3',
        ];

        $top = array_slice($report->staff, 0, 3);
        if ($top === []) {
            $lines[] = 'No attendance-tracked staff in this period.';
        }

        foreach ($top as $index => $row) {
            $lines[] = sprintf(
                '%d. %s — Active %s · closes %s · misses %s',
                $index + 1,
                $row->name,
                AgentPerformanceDuration::format($row->activeSeconds),
                $this->count($row->manualClosed),
                $this->count($row->agentMissTotal),
            );
        }

        $attention = array_values(array_filter(
            $report->staff,
            fn (AgentPerformanceStaffRow $row): bool => ($row->agentMissTotal ?? 0) > 0
                || ($row->autoLogouts ?? 0) >= 15,
        ));

        $lines[] = '';
        $lines[] = 'Needs attention';

        if ($attention === []) {
            $lines[] = 'None';
        }

        foreach ($attention as $row) {
            $lines[] = sprintf(
                '%s — agent-miss %s · auto-logouts %s',
                $row->name,
                $this->count($row->agentMissTotal),
                $this->count($row->autoLogouts),
            );
        }

        $lines[] = '';
        $lines[] = 'System summary';
        $lines[] = 'Unassigned missed: '.$this->count($report->unassignedMiss);
        $lines[] = 'Customer-inactive auto-closes: '.$this->count($report->customerInactive);
        $lines[] = 'Total staff auto-logouts: '.$this->count($report->totalStaffAutoLogouts);

        $footnote = $report->window->coverageFootnote();
        if ($footnote !== null) {
            $lines[] = '';
            $lines[] = $footnote;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<AgentPerformanceStaffRow>  $staff
     */
    private function sumMeasured(array $staff, string $property): ?int
    {
        $seen = false;
        $total = 0;

        foreach ($staff as $row) {
            $value = $row->{$property} ?? null;
            if ($value === null) {
                continue;
            }

            $seen = true;
            $total += (int) $value;
        }

        return $seen ? $total : null;
    }

    private function renderFull(AgentPerformanceReport $report): string
    {
        $lines = [
            'Agent performance — '.$report->window->label,
            'Snapshot: '.$report->snapshotLabel(),
            '',
        ];

        if ($report->staff === []) {
            $lines[] = 'No attendance-tracked staff in this period.';
            $lines[] = '';
        }

        foreach ($report->staff as $index => $row) {
            $rank = $index + 1;
            $lines[] = $rank.'. '.$row->name;
            $lines[] = sprintf(
                'Active %s · Idle %s · Online %s',
                AgentPerformanceDuration::format($row->activeSeconds),
                AgentPerformanceDuration::format($row->idleSeconds),
                AgentPerformanceDuration::format($row->onlineSeconds),
            );
            $lines[] = 'Manual closed: '.$this->count($row->manualClosed);
            $lines[] = sprintf(
                'Agent-miss: %s (Overdue appointment 3d: %s, Idle 7d: %s)',
                $this->count($row->agentMissTotal),
                $this->count($row->overdueMiss),
                $this->count($row->idleMiss),
            );
            $lines[] = 'Auto-logouts (15m): '.$this->count($row->autoLogouts);
            $lines[] = '';
        }

        $lines[] = 'System summary';
        $lines[] = 'Unassigned missed: '.$this->count($report->unassignedMiss);
        $lines[] = 'Customer-inactive auto-closes: '.$this->count($report->customerInactive);
        $lines[] = 'Total staff auto-logouts: '.$this->count($report->totalStaffAutoLogouts);

        $footnote = $report->window->coverageFootnote();

        if ($footnote !== null) {
            $lines[] = '';
            $lines[] = $footnote;
        }

        return implode("\n", $lines);
    }

    private function count(?int $value): string
    {
        return $value === null ? '—' : (string) $value;
    }
}
