<?php

namespace App\Services\Operations\AgentPerformance;

use App\Enums\LeaveDuration;

final class AgentPerformanceSuperAdminFormatter
{
    private const LINE_WIDTH = 34;

    private const NAME_WIDTH = 10;

    public function __construct(
        private readonly AgentPerformanceMessageChunker $chunker,
        private readonly StaffDisplayNames $names = new StaffDisplayNames,
    ) {}

    /**
     * @return list<string>
     */
    public function chunks(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context = null): array
    {
        $rendered = $this->render($report, $context);

        if ($this->ownerCompactMode($report) && str_contains($rendered, '<pre>')) {
            return $this->packHtml($rendered);
        }

        return $this->chunker->chunk($rendered);
    }

    public function render(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context = null): string
    {
        if ($this->ownerCompactMode($report)) {
            return $this->renderCompact($report, $context);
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

    private function renderCompact(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context): string
    {
        $labels = $this->names->labels(array_map(
            static fn (AgentPerformanceStaffRow $row): array => ['id' => $row->userId, 'name' => $row->name],
            $report->staff,
        ));

        $ranked = [];
        $leaveLines = [];

        foreach ($report->staff as $row) {
            $leave = $context?->leaveByUserId[$row->userId] ?? null;
            $label = $labels[$row->userId] ?? $row->name;

            if ($leave === LeaveDuration::FullDay) {
                $login = $this->compactDuration($row->onlineSeconds);
                $leaveLines[] = $label.($login !== '—' && $login !== '0:00' ? ' (Full Day · '.$login.' login)' : '');

                continue;
            }

            if ($leave === LeaveDuration::HalfDay && $row->activeSeconds !== null && $row->activeSeconds <= 0) {
                $leaveLines[] = $label;

                continue;
            }

            $ranked[] = $row;
        }

        $table = [$this->tableLine('#', 'Name', 'Act', 'Idle', 'C', 'M', 'L', header: true)];

        foreach ($ranked as $index => $row) {
            $table[] = $this->tableLine(
                (string) ($index + 1),
                $labels[$row->userId] ?? $row->name,
                $this->compactDuration($row->activeSeconds),
                $this->compactDuration($row->idleSeconds),
                $this->count($row->manualClosed),
                $this->count($row->agentMissTotal),
                $this->count($row->autoLogouts),
            );
        }

        $footer = [];
        if ($leaveLines !== []) {
            $footer[] = 'Leave: '.implode(', ', array_map($this->escape(...), $leaveLines));
        }

        $footer[] = sprintf(
            'System: %s unassigned · %s auto-close · %s L',
            $this->count($report->unassignedMiss),
            $this->count($report->customerInactive),
            $this->count($report->totalStaffAutoLogouts),
        );
        $footer[] = 'L Logouts · C Manual closed · M Agent-miss';

        return $this->header($report)."\n\n"
            .'<pre>'."\n".implode("\n", $table)."\n".'</pre>'."\n\n"
            .implode("\n", $footer);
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
                $this->compactDuration($row->activeSeconds),
                $this->compactDuration($row->idleSeconds),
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

    private function header(AgentPerformanceReport $report): string
    {
        if ($report->window->period !== 'daily') {
            return $report->window->label;
        }

        $at = $report->window->snapshotAt->copy()->timezone(AgentPerformanceWindow::TIMEZONE);

        return 'Daily · '.$at->format('j M').' · '.$at->format('H:i').' IST';
    }

    private function tableLine(
        string $rank,
        string $name,
        string $active,
        string $idle,
        string $manual,
        string $miss,
        string $logouts,
        bool $header = false,
    ): string {
        $rankText = $this->pad($rank, 2);
        $nameText = $this->pad($this->clip($name, self::NAME_WIDTH), self::NAME_WIDTH);
        $activeText = $this->pad($active, 5);
        $idleText = $this->pad($idle, 5);
        $manualText = $this->padLeft($manual, 2);
        $missText = $this->padLeft($miss, 2);
        $logoutText = $this->padLeft($logouts, 2);

        $line = $rankText.' '.$this->escape($nameText).' '.$this->escape($activeText).' '.$this->escape($idleText)
            .' '.$manualText.' '.$missText.' '.$logoutText;

        if (mb_strlen(strip_tags($line)) > self::LINE_WIDTH && ! $header) {
            $nameText = $this->pad($this->clip($name, 8), 8);
            $line = $rankText.' '.$this->escape($nameText).' '.$this->escape($activeText).' '.$this->escape($idleText)
                .' '.$manualText.' '.$missText.' '.$logoutText;
        }

        return $line;
    }

    /**
     * @return list<string>
     */
    private function packHtml(string $message): array
    {
        $limit = AgentPerformanceMessageChunker::TELEGRAM_LIMIT;

        if (mb_strlen($message) <= $limit) {
            return [$message];
        }

        return $this->chunker->chunk($message, $limit);
    }

    private function count(?int $value): string
    {
        return $value === null ? '—' : (string) $value;
    }

    private function clip(string $value, int $width): string
    {
        if (mb_strlen($value) <= $width) {
            return $value;
        }

        return mb_substr($value, 0, $width);
    }

    private function pad(string $value, int $width): string
    {
        $length = mb_strlen($value);

        if ($length >= $width) {
            return $value;
        }

        return $value.str_repeat(' ', $width - $length);
    }

    private function padLeft(string $value, int $width): string
    {
        $length = mb_strlen($value);

        if ($length >= $width) {
            return $value;
        }

        return str_repeat(' ', $width - $length).$value;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function compactDuration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        $seconds = max(0, $seconds);

        return sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
}