<?php

namespace App\Services\Cases;

final class LegacyBacklogCleanupResult
{
    public function __construct(
        public readonly bool $dryRun,
        public readonly bool $applyBlockedByFlag,
        public readonly int $minAgeDays,
        public readonly int $eligible,
        public readonly int $closed,
        public readonly int $protected,
        public readonly int $unreliable,
        public readonly int $unassignedEligible,
        public readonly int $belowMinimumAge,
    ) {}
}
