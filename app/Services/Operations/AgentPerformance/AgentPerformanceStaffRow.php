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
    ) {}
}
