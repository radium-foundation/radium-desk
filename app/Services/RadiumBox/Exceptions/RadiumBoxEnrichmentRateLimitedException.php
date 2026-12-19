<?php

namespace App\Services\RadiumBox\Exceptions;

class RadiumBoxEnrichmentRateLimitedException extends RadiumBoxEnrichmentRetryException
{
    public function __construct(
        string $message,
        public readonly int $delaySeconds,
    ) {
        parent::__construct($message);
    }
}
