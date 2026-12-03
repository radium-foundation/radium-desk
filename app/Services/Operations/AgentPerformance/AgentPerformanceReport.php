<?php

namespace App\Services\Operations\AgentPerformance;

final class AgentPerformanceReport
{
    /**
     * @param  list<AgentPerformanceStaffRow>  $staff
     */
    public function __construct(
        public readonly AgentPerformanceWindow $window,
        public readonly array $staff,
        public readonly ?int $unassignedMiss,
        public readonly ?int $customerInactive,
        public readonly ?int $totalStaffAutoLogouts,
    ) {}

    public function snapshotLabel(): string
    {
        return $this->window->snapshotAt
            ->copy()
            ->timezone(AgentPerformanceWindow::TIMEZONE)
            ->format('j M Y, H:i').' IST';
    }
}
