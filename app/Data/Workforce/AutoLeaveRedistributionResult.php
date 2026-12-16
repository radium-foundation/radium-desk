<?php

namespace App\Data\Workforce;

readonly class AutoLeaveRedistributionResult
{
    public function __construct(
        public bool $enabled,
        public int $reassigned,
        public int $leftInPlace,
    ) {}

    public static function disabled(): self
    {
        return new self(enabled: false, reassigned: 0, leftInPlace: 0);
    }
}
