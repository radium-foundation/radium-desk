<?php

namespace App\Services\Operations\AgentPerformance;

use Illuminate\Support\Carbon;

final class AgentPerformanceWindow
{
    public const TIMEZONE = 'Asia/Kolkata';

    public const SESSIONS_AVAILABLE_FROM = '2026-07-01';

    public const ATTRIBUTIONS_AVAILABLE_FROM = '2026-12-03';

    public function __construct(
        public readonly string $period,
        public readonly string $label,
        public readonly Carbon $startsAt,
        public readonly Carbon $endsAt,
        public readonly Carbon $snapshotAt,
        public readonly string $windowKey,
        public readonly bool $sessionsCovered,
        public readonly bool $sessionsPartial,
        public readonly bool $attributionsCovered,
        public readonly bool $attributionsPartial,
    ) {}

    /**
     * Daily is half-open at endsAt. Other periods keep the historical inclusive end.
     */
    public function endComparison(): string
    {
        return $this->period === 'daily' ? '<' : '<=';
    }

    /**
     * Weekly, monthly, and FY group boards show active time as a percent of
     * scheduled shift hours. Daily and Sunday Duty keep the logout count.
     */
    public function showsActiveShiftPercent(): bool
    {
        return in_array($this->period, ['weekly', 'monthly', 'fy'], true);
    }

    public function sessionsQueryStart(): Carbon
    {
        $available = self::availabilityStart(self::SESSIONS_AVAILABLE_FROM);

        return $this->startsAt->greaterThan($available) ? $this->startsAt->copy() : $available;
    }

    public function attributionsQueryStart(): Carbon
    {
        $available = self::availabilityStart(self::ATTRIBUTIONS_AVAILABLE_FROM);

        return $this->startsAt->greaterThan($available) ? $this->startsAt->copy() : $available;
    }

    public function coverageFootnote(): ?string
    {
        $notes = [];

        if (! $this->sessionsCovered) {
            $notes[] = 'Work-session telemetry is not available for this period (measured from '.self::SESSIONS_AVAILABLE_FROM.').';
        } elseif ($this->sessionsPartial) {
            $notes[] = 'Work sessions are measured from '.self::SESSIONS_AVAILABLE_FROM.'. Earlier dates in this period are not included.';
        }

        if (! $this->attributionsCovered) {
            $notes[] = 'Closure attributions are not available for this period (measured from '.self::ATTRIBUTIONS_AVAILABLE_FROM.').';
        } elseif ($this->attributionsPartial) {
            $notes[] = 'Closure attributions are measured from '.self::ATTRIBUTIONS_AVAILABLE_FROM.'. Earlier dates in this period are not included.';
        }

        return $notes === [] ? null : implode(' ', $notes);
    }

    public static function availabilityStart(string $date): Carbon
    {
        return Carbon::parse($date.' 00:00:00', self::TIMEZONE);
    }

    public static function describeCoverage(Carbon $startsAt, Carbon $endsAt, string $availableFrom): array
    {
        $available = self::availabilityStart($availableFrom);

        if ($endsAt->lt($available)) {
            return ['covered' => false, 'partial' => false];
        }

        if ($startsAt->lt($available)) {
            return ['covered' => true, 'partial' => true];
        }

        return ['covered' => true, 'partial' => false];
    }
}
