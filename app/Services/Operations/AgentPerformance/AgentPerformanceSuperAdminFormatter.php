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
