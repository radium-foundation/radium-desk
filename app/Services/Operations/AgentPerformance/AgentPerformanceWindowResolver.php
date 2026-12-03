<?php

namespace App\Services\Operations\AgentPerformance;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class AgentPerformanceWindowResolver
{
    public const PERIODS = ['daily', 'weekly', 'monthly', 'fy'];

    public function resolve(string $period, ?string $date = null, ?Carbon $now = null): AgentPerformanceWindow
    {
        if (! in_array($period, self::PERIODS, true)) {
            throw new InvalidArgumentException('Unsupported agent performance period.');
        }

        $now = ($now ?? now())->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        $anchor = $date === null
            ? $now->copy()
            : $this->parseDate($date);

        $window = match ($period) {
            'daily' => $this->daily($anchor, $now, $date !== null),
            'weekly' => $this->weekly($anchor),
            'monthly' => $this->monthly($anchor),
            'fy' => $this->financialYear($anchor),
        };

        $sessions = AgentPerformanceWindow::describeCoverage(
            $window['startsAt'],
            $window['endsAt'],
            AgentPerformanceWindow::SESSIONS_AVAILABLE_FROM,
        );
        $attributions = AgentPerformanceWindow::describeCoverage(
            $window['startsAt'],
            $window['endsAt'],
            AgentPerformanceWindow::ATTRIBUTIONS_AVAILABLE_FROM,
        );

        return new AgentPerformanceWindow(
            period: $period,
            label: $window['label'],
            startsAt: $window['startsAt'],
            endsAt: $window['endsAt'],
            snapshotAt: $window['snapshotAt'],
            windowKey: $window['windowKey'],
            sessionsCovered: $sessions['covered'],
            sessionsPartial: $sessions['partial'],
            attributionsCovered: $attributions['covered'],
            attributionsPartial: $attributions['partial'],
        );
    }

    /**
     * @return array{label: string, startsAt: Carbon, endsAt: Carbon, snapshotAt: Carbon, windowKey: string}
     */
    private function daily(Carbon $anchor, Carbon $now, bool $explicitDate): array
    {
        $day = $anchor->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $scheduledCutoff = $day->copy()->setTime(18, 30, 0);

        if (! $explicitDate) {
            $snapshot = $now->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
            $day = $snapshot->copy()->startOfDay();
            $scheduledCutoff = $day->copy()->setTime(18, 30, 0);
        } else {
            $snapshot = $scheduledCutoff->copy();
        }

        if ($snapshot->lt($day)) {
            $snapshot = $day->copy();
        }

        $end = $snapshot->copy();

        return [
            'label' => 'Daily · '.$day->format('j M Y'),
            'startsAt' => $day,
            'endsAt' => $end,
            'snapshotAt' => $snapshot,
            'windowKey' => $day->toDateString(),
        ];
    }

    /**
     * @return array{label: string, startsAt: Carbon, endsAt: Carbon, snapshotAt: Carbon, windowKey: string}
     */
    private function weekly(Carbon $anchor): array
    {
        $anchorDay = $anchor->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $cursor = $anchorDay->copy()->subDay();

        while ($cursor->dayOfWeek !== Carbon::SUNDAY) {
            $cursor->subDay();
        }

        $endsAt = $cursor->copy()->setTime(23, 59, 59);
        $startsAt = $cursor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $snapshot = $anchor->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        if ($anchor->isStartOfDay()) {
            $snapshot = $anchorDay->copy()->setTime(9, 30, 0);
        }

        return [
            'label' => 'Weekly · '.$startsAt->format('j M').'–'.$endsAt->format('j M Y'),
            'startsAt' => $startsAt,
            'endsAt' => $endsAt,
            'snapshotAt' => $snapshot,
            'windowKey' => $startsAt->toDateString().'/'.$endsAt->toDateString(),
        ];
    }

    /**
     * @return array{label: string, startsAt: Carbon, endsAt: Carbon, snapshotAt: Carbon, windowKey: string}
     */
    private function monthly(Carbon $anchor): array
    {
        $anchorDay = $anchor->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $startsAt = $anchorDay->copy()->startOfMonth()->subMonth()->startOfDay();
        $endsAt = $startsAt->copy()->endOfMonth()->setTime(23, 59, 59);
        $snapshot = $anchor->isStartOfDay()
            ? $anchorDay->copy()->setTime(10, 0, 0)
            : $anchor->copy()->timezone(AgentPerformanceWindow::TIMEZONE);

        return [
            'label' => 'Monthly · '.$startsAt->format('F Y'),
            'startsAt' => $startsAt,
            'endsAt' => $endsAt,
            'snapshotAt' => $snapshot,
            'windowKey' => $startsAt->format('Y-m'),
        ];
    }

    /**
     * @return array{label: string, startsAt: Carbon, endsAt: Carbon, snapshotAt: Carbon, windowKey: string}
     */
    private function financialYear(Carbon $anchor): array
    {
        $anchorDay = $anchor->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        $year = (int) $anchorDay->year;
        $currentFyStartYear = $anchorDay->month >= 4 ? $year : $year - 1;
        $startYear = $currentFyStartYear - 1;
        $startsAt = Carbon::create($startYear, 4, 1, 0, 0, 0, AgentPerformanceWindow::TIMEZONE);
        $endsAt = Carbon::create($startYear + 1, 3, 31, 23, 59, 59, AgentPerformanceWindow::TIMEZONE);
        $label = sprintf('FY %d-%02d', $startYear, ($startYear + 1) % 100);
        $snapshot = $anchor->isStartOfDay()
            ? $anchorDay->copy()->startOfDay()->setTime(10, 15, 0)
            : $anchorDay->copy();

        return [
            'label' => $label,
            'startsAt' => $startsAt,
            'endsAt' => $endsAt,
            'snapshotAt' => $snapshot,
            'windowKey' => sprintf('%d-%02d', $startYear, ($startYear + 1) % 100),
        ];
    }

    private function parseDate(string $date): Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidArgumentException('Agent performance date must be YYYY-MM-DD in IST.');
        }

        $parsed = Carbon::createFromFormat('Y-m-d', $date, AgentPerformanceWindow::TIMEZONE);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Agent performance date must be YYYY-MM-DD in IST.');
        }

        return $parsed->startOfDay();
    }
}
