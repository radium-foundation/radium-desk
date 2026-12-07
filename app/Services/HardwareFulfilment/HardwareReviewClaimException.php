<?php

namespace App\Services\HardwareFulfilment;

use RuntimeException;

final class HardwareReviewClaimException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $httpStatus,
    ) {
        parent::__construct($message);
    }
}
