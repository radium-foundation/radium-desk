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
     * Sunday duty is the explicit daily window for the day before a Monday report:
     * [Saturday 18:30:00 IST, Sunday 18:30:00 IST). Other periods and Tue–Sat dailies
     * have no Sunday duty window. The Monday board stays whatever resolve() already
     * returned, so an on-time 18:30 Monday run meets this window at one instant.
     */
    public function sundayDutyWindow(AgentPerformanceWindow $daily): ?AgentPerformanceWindow
    {
        if ($daily->period !== 'daily') {
            return null;
        }

        $reportDay = Carbon::createFromFormat('Y-m-d', $daily->windowKey, AgentPerformanceWindow::TIMEZONE);

        if ($reportDay === false || $reportDay->dayOfWeek !== Carbon::MONDAY) {
            return null;
        }

        return $this->resolve('daily', $reportDay->copy()->subDay()->toDateString());
    }

    /**
     * Daily windows are half-open [startsAt, endsAt). Counts use `< endsAt`, so the
     * ending instant belongs to the next window. Weekly, monthly, and FY stay inclusive.
     *
     * Explicit date (scheduled backfill, `--date=`): [previous day 18:30:00 IST, report
     * day 18:30:00 IST). Consecutive dates share only that boundary, with zero gap.
     *
     * Live run (no date), including the 18:30 IST scheduler: [snapshotAt - 24h, snapshotAt).
     * A snapshot at exactly 18:30:00 matches the explicit window, so consecutive on-time
     * 18:30 runs are contiguous. Ending at the live clock, rather than extending from
     * yesterday 18:30 through a late snapshot, keeps that shared instant from being
     * counted in both reports.
     *
     * @return array{label: string, startsAt: Carbon, endsAt: Carbon, snapshotAt: Carbon, windowKey: string}
     */
    private function daily(Carbon $anchor, Carbon $now, bool $explicitDate): array
    {
        $timezone = AgentPerformanceWindow::TIMEZONE;

        if ($explicitDate) {
            $reportDay = $anchor->copy()->timezone($timezone)->startOfDay();
            $endsAt = $reportDay->copy()->setTime(18, 30, 0);
            $startsAt = $endsAt->copy()->subDay();
            $snapshot = $endsAt->copy();
        } else {
            $snapshot = $now->copy()->timezone($timezone);
            $endsAt = $snapshot->copy();
            $startsAt = $snapshot->copy()->subHours(24);
            $reportDay = $snapshot->copy()->startOfDay();
        }

        return [
            'label' => 'Daily · '.$reportDay->format('j M Y'),
            'startsAt' => $startsAt,
            'endsAt' => $endsAt,
            'snapshotAt' => $snapshot,
            'windowKey' => $reportDay->toDateString(),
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
