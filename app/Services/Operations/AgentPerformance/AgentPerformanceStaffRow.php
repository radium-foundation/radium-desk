<?php

namespace App\Services\Operations\AgentPerformance;

final class AgentPerformanceStaffRow
{
    public function __construct(
        public readonly int $userId,
        public readonly string $name,
        public readonly ?int $activeSeconds,
        public readonly ?int $idleSeconds,
        public readonly ?int $onlineSeconds,
        public readonly ?int $manualClosed,
        public readonly ?int $agentMissTotal,
        public readonly ?int $overdueMiss,
        public readonly ?int $idleMiss,
        public readonly ?int $autoLogouts,
        public readonly ?int $scheduledShiftSeconds = null,
    ) {}

    /**
     * True when this window recorded active time, a login, or an action.
     * Zeroes are not work, so off-duty staff can be left off a duty summary.
     */
    public function recordedWork(): bool
    {
        foreach ([
            $this->activeSeconds,
            $this->idleSeconds,
            $this->onlineSeconds,
            $this->manualClosed,
            $this->agentMissTotal,
            $this->autoLogouts,
        ] as $value) {
            if ($value !== null && $value > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sunday Duty lists people who actually worked. A login under one minute
     * with no desk actions (the board line 0:00 and 0) is an accidental glance.
     */
    public function qualifiesForSundayDuty(): bool
    {
        if (! $this->recordedWork()) {
            return false;
        }

        $actions = ($this->manualClosed ?? 0) + ($this->agentMissTotal ?? 0);

        return ($this->activeSeconds ?? 0) >= 60 || $actions > 0;
    }
}
