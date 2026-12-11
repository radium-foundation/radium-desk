<?php

namespace App\Services\Operations\AgentPerformance;

use App\Enums\LeaveDuration;

class AgentPerformanceGroupFormatter
{
    public ?string $chunkError = null;

    private const LEGEND = 'L Logouts';

    private const ACTIVE_PERCENT_LEGEND = '% Active of shift';

    private const LINE_WIDTH = 27;

    private const NAME_WIDTH = 12;

    private const ACTIVE_WIDTH = 6;

    private const LOGOUT_WIDTH = 3;

    private const PERCENT_WIDTH = 4;

    public function __construct(
        private readonly AgentPerformanceMessageChunker $chunker,
        private readonly TeamCallChampionRanker $callChampion,
        private readonly StaffDisplayNames $names = new StaffDisplayNames,
    ) {}

    /**
     * @return list<string>
     */
    public function chunks(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context = null, int $limit = AgentPerformanceMessageChunker::TELEGRAM_LIMIT, ?string $title = null): array
    {
        $this->chunkError = null;
        $composed = $this->compose($report, $context, $title);
        $chunks = $this->pack($composed['header'], $composed['table'], $composed['footer'], $composed['legend'], $limit);

        if ($chunks === []) {
            $this->chunkError = 'The leaderboard table could not be split into valid HTML messages.';
        }

        return $chunks;
    }

    public function render(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context = null, ?string $title = null): string
    {
        $chunks = $this->chunks($report, $context, AgentPerformanceMessageChunker::TELEGRAM_LIMIT, $title);

        return implode("\n\n", $chunks);
    }

    /**
     * Plain-text chunking stays available for callers that are not HTML.
     *
     * @return list<string>
     */
    public function chunkPlain(string $message, int $limit = AgentPerformanceMessageChunker::TELEGRAM_LIMIT): array
    {
        return $this->chunker->chunk($message, $limit);
    }

    /**
     * @return array{header: string, table: list<string>, footer: string, legend: string}
     */
    private function compose(AgentPerformanceReport $report, ?AgentPerformanceGroupContext $context, ?string $title = null): array
    {
        $labels = $this->names->labels(array_map(
            static fn (AgentPerformanceStaffRow $row): array => ['id' => $row->userId, 'name' => $row->name],
            $report->staff,
        ));
        $worked = $context?->workedUserIds === null
            ? null
            : array_fill_keys($context->workedUserIds, true);
        $ranked = [];
        $onLeave = [];
        $notLoggedIn = [];

        foreach ($report->staff as $row) {
            $leave = $context->leaveByUserId[$row->userId] ?? null;
            $label = $labels[$row->userId] ?? $row->name;

            if ($leave === LeaveDuration::FullDay) {
                $onLeave[] = $label;

                continue;
            }

            if ($leave === LeaveDuration::HalfDay && $row->activeSeconds !== null && $row->activeSeconds <= 0) {
                $onLeave[] = $label;

                continue;
            }

            if ($worked !== null && ! isset($worked[$row->userId]) && $leave === null) {
                $notLoggedIn[] = $label;

                continue;
            }

            $ranked[] = $row;
        }

        $activePercent = $report->window->showsActiveShiftPercent();
        $fourthWidth = $activePercent ? self::PERCENT_WIDTH : self::LOGOUT_WIDTH;
        $legend = $activePercent ? self::ACTIVE_PERCENT_LEGEND : self::LEGEND;
        $table = [$this->line('#', 'Name', 'Act', $activePercent ? '%' : 'L', $fourthWidth)];

        if ($ranked === [] && $report->staff === []) {
            $table[] = $this->line('-', 'None', '—', '—', $fourthWidth);
        }

        foreach ($ranked as $index => $row) {
            $table[] = $this->line(
                (string) ($index + 1),
                $labels[$row->userId] ?? $row->name,
                $this->active($row->activeSeconds),
                $activePercent ? $this->activePercent($row) : $this->count($row->autoLogouts),
                $fourthWidth,
            );
        }

        $footer = [];

        if ($context !== null) {
            sort($onLeave);
            $footer[] = 'Leave: '.($onLeave === [] ? '—' : implode(', ', array_map($this->escape(...), $onLeave)));
        }

        if ($context?->workedUserIds !== null) {
            sort($notLoggedIn);
            $footer[] = 'Not logged in: '.($notLoggedIn === [] ? '—' : implode(', ', array_map($this->escape(...), $notLoggedIn)));
        }

        if ($context !== null && ! $context->callsUnavailable) {
            $eligibleIds = array_map(
                static fn (AgentPerformanceStaffRow $row): int => $row->userId,
                $ranked,
            );
            $callers = $this->callChampion->ranked($report->staff, $context->callsByUserId, $eligibleIds);

            if ($callers !== []) {
                $summary = array_map(
                    fn (array $caller): string => $this->escape($labels[$caller['userId']] ?? $caller['name']).' ('.$caller['calls'].')',
                    $callers,
                );
                $footer[] = '★ Calls: '.implode(', ', $summary);
            }

            $inbox = $context->inboxSnapshot;
            if ($inbox !== null) {
                $footer[] = $this->escape($inbox->headline);
                foreach ($inbox->agentLines as $line) {
                    $footer[] = $this->escape($line);
                }
                if ($inbox->pendingLine !== null) {
                    $footer[] = $this->escape($inbox->pendingLine);
                }
            }
        }

        $footer[] = $legend;

        return [
            'header' => $title ?? $this->header($report),
            'table' => $table,
            'footer' => implode("\n", $footer),
            'legend' => $legend,
        ];
    }

    /**
     * @param  list<string>  $table
     * @return list<string>
     */
    private function pack(string $header, array $table, string $footer, string $legend, int $limit): array
    {
        $whole = $this->message($header, $table, $footer);

        if (mb_strlen($whole) <= $limit) {
            return [$whole];
        }

        $headerRow = $table[0];
        $rows = array_slice($table, 1);
        $chunks = [];
        $batch = [];

        $flush = function (array $batch, bool $withFooter) use (&$chunks, $header, $headerRow, $footer, $legend, $limit): bool {
            $text = $this->message($header, array_merge([$headerRow], $batch), $withFooter ? $footer : $legend);

            if (mb_strlen($text) > $limit) {
                return false;
            }

            $chunks[] = $text;

            return true;
        };

        foreach ($rows as $row) {
            $trial = array_merge($batch, [$row]);
            $candidate = $this->message($header, array_merge([$headerRow], $trial), $footer);

            if (mb_strlen($candidate) <= $limit) {
                $batch = $trial;

                continue;
            }

            if ($batch === [] || ! $flush($batch, false)) {
                return [];
            }

            $batch = [$row];
        }

        if ($batch === [] || ! $flush($batch, true)) {
            return [];
        }

        foreach ($chunks as $chunk) {
            if (substr_count($chunk, '<pre>') !== substr_count($chunk, '</pre>')) {
                return [];
            }
        }

        return $chunks;
    }

    /**
     * @param  list<string>  $table
     */
    private function message(string $header, array $table, string $footer): string
    {
        return $header."\n\n<pre>\n".implode("\n", $table)."\n</pre>\n\n".$footer;
    }

    private function header(AgentPerformanceReport $report): string
    {
        if ($report->window->period !== 'daily') {
            return $report->window->label;
        }

        $at = $report->window->snapshotAt->copy()->timezone(AgentPerformanceWindow::TIMEZONE);

        return 'Daily · '.$at->format('j M').' · '.$at->format('H:i').' IST';
    }

    private function line(string $rank, string $name, string $active, string $fourth, int $fourthWidth): string
    {
        $rankText = $this->pad($rank, 2);
        $activeText = $this->pad($active, self::ACTIVE_WIDTH);
        $fourthText = $this->padLeft($fourth, $fourthWidth);
        $nameWidth = self::LINE_WIDTH - mb_strlen($rankText) - mb_strlen($activeText) - mb_strlen($fourthText) - 3;
        $nameWidth = max(1, min(self::NAME_WIDTH, $nameWidth));
        $nameText = $this->pad($this->clip($name, $nameWidth), $nameWidth);

        return $rankText
            .' '.$this->escape($nameText)
            .' '.$this->escape($activeText)
            .' '.$fourthText;
    }

    private function activePercent(AgentPerformanceStaffRow $row): string
    {
        $scheduled = $row->scheduledShiftSeconds;

        if ($scheduled === null || $scheduled <= 0 || $row->activeSeconds === null) {
            return '—';
        }

        $active = max(0, $row->activeSeconds);

        return ((int) round(($active / $scheduled) * 100)).'%';
    }

    private function active(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        $seconds = max(0, $seconds);

        return sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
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
}
