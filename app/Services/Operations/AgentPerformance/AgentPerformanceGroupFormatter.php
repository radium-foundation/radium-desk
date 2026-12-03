<?php

namespace App\Services\Operations\AgentPerformance;

use App\Enums\LeaveDuration;

final class AgentPerformanceGroupFormatter
{
    public function __construct(
        private readonly AgentPerformanceMessageChunker $chunker,
        private readonly TeamCallChampionRanker $callChampion,
    ) {}

    /**
     * @return list<string>
     */
    public function chunks(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context = null): array
    {
        return $this->chunker->chunk($this->render($report, $context));
    }

    public function render(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context = null): string
    {
        $lines = [
            $report->window->label,
            'Snapshot: '.$report->snapshotLabel(),
            '',
            '⏱ Active · ✅ Closed · ❌ Missed · 🔌 Logouts',
            '',
        ];

        $ranked = [];
        $onLeave = [];

        foreach ($report->staff as $row) {
            $leave = $context->leaveByUserId[$row->userId] ?? null;

            if ($leave === LeaveDuration::FullDay) {
                $onLeave[] = $row->name;

                continue;
            }

            if ($leave === LeaveDuration::HalfDay && $row->activeSeconds !== null && $row->activeSeconds <= 0) {
                $onLeave[] = $row->name.' (Half-day)';

                continue;
            }

            $ranked[] = [
                'row' => $row,
                'halfDay' => $leave === LeaveDuration::HalfDay,
            ];
        }

        if ($report->staff === []) {
            $lines[] = 'No attendance-tracked staff in this period.';
        }

        foreach ($ranked as $index => $entry) {
            $row = $entry['row'];
            $rank = $index + 1;
            $marker = match ($rank) {
                1 => '🥇 ',
                2 => '🥈 ',
                3 => '🥉 ',
                default => $rank.'. ',
            };
            $suffix = $entry['halfDay'] ? ' (Half-day)' : '';

            $lines[] = sprintf(
                '%s%s%s — %s | ✅%s ❌%s 🔌%s',
                $marker,
                $row->name,
                $suffix,
                AgentPerformanceDuration::formatMinutes($row->activeSeconds),
                $this->count($row->manualClosed),
                $this->count($row->agentMissTotal),
                $this->count($row->autoLogouts),
            );
        }

        if ($onLeave !== []) {
            sort($onLeave);
            $lines[] = '';
            $lines[] = '🌴 On Leave: '.implode(', ', $onLeave);
        }

        if ($context !== null && ! $context->callsUnavailable) {
            $eligibleIds = array_map(
                fn (array $entry): int => $entry['row']->userId,
                $ranked,
            );
            $callers = $this->callChampion->ranked($report->staff, $context->callsByUserId, $eligibleIds);

            if ($callers !== []) {
                $summary = array_map(
                    fn (array $caller): string => $caller['name'].' ('.$caller['calls'].')',
                    $callers,
                );
                $lines[] = '';
                $lines[] = '⭐ Call Champion: '.$callers[0]['name'];
                $lines[] = '📞 Calls: '.implode(', ', $summary);
            }
        }

        return implode("\n", $lines);
    }

    private function count(?int $value): string
    {
        return $value === null ? '—' : (string) $value;
    }
}
