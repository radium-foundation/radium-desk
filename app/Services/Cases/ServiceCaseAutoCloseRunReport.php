<?php

namespace App\Services\Cases;

final class ServiceCaseAutoCloseRunReport
{
    public function __construct(
        public readonly bool $enabled,
        public readonly int $examined = 0,
        public readonly int $closedOverdue = 0,
        public readonly int $closedIdle = 0,
        public readonly int $protected = 0,
        public readonly int $unreliable = 0,
        public readonly int $notEligible = 0,
        public readonly int $skippedNotOpen = 0,
    ) {}

    public static function disabled(): self
    {
        return new self(enabled: false);
    }

    public function closed(): int
    {
        return $this->closedOverdue + $this->closedIdle;
    }
}
