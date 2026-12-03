<?php

namespace App\Services\Operations\AgentPerformance;

final class AgentPerformanceGroupFormatter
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
            $report->window->label,
            'Snapshot: '.$report->snapshotLabel(),
            '',
        ];

        if ($report->staff === []) {
            $lines[] = 'No attendance-tracked staff in this period.';
        }

        foreach ($report->staff as $index => $row) {
            $rank = $index + 1;
            $marker = match ($rank) {
                1 => '🥇 ',
                2 => '🥈 ',
                3 => '🥉 ',
                default => '',
            };

            $lines[] = sprintf(
                '%d. %s%s — Active %s · Manual %s · Agent-miss %s · Logouts %s',
                $rank,
                $marker,
                $row->name,
                AgentPerformanceDuration::format($row->activeSeconds),
                $this->count($row->manualClosed),
                $this->count($row->agentMissTotal),
                $this->count($row->autoLogouts),
            );
        }

        $lines[] = '';
        $lines[] = 'Ranking is based on Active Desk Time.';

        return implode("\n", $lines);
    }

    private function count(?int $value): string
    {
        return $value === null ? '—' : (string) $value;
    }
}
