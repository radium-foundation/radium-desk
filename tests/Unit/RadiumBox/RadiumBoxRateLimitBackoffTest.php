<?php

namespace Tests\Unit\RadiumBox;

use App\Services\RadiumBox\RadiumBoxEnrichmentRetryPolicy;
use Tests\TestCase;

class RadiumBoxRateLimitBackoffTest extends TestCase
{
    public function test_retry_after_header_is_honored(): void
    {
        $policy = new RadiumBoxEnrichmentRetryPolicy;

        $this->assertSame(12, $policy->rateLimitDelaySeconds(12, 1));
        $this->assertSame(90, $policy->rateLimitDelaySeconds(90, 3));
    }

    public function test_missing_retry_after_uses_jittered_exponential_backoff(): void
    {
        $policy = new RadiumBoxEnrichmentRetryPolicy;

        $first = $policy->rateLimitDelaySeconds(null, 1);
        $second = $policy->rateLimitDelaySeconds(null, 2);
        $third = $policy->rateLimitDelaySeconds(null, 3);

        $this->assertGreaterThanOrEqual(60, $first);
        $this->assertLessThanOrEqual(75, $first);
        $this->assertGreaterThanOrEqual(180, $second);
        $this->assertLessThanOrEqual(195, $second);
        $this->assertGreaterThanOrEqual(600, $third);
        $this->assertLessThanOrEqual(615, $third);
    }
}
