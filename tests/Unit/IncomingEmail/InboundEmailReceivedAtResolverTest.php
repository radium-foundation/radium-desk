<?php

namespace Tests\Unit\IncomingEmail;

use App\Services\IncomingEmail\InboundEmailReceivedAtResolver;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InboundEmailReceivedAtResolverTest extends TestCase
{
    private InboundEmailReceivedAtResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Kolkata']);
        $this->resolver = app(InboundEmailReceivedAtResolver::class);
    }

    public function test_prefers_gmail_internal_date_over_stale_rfc_date_header(): void
    {
        $internalAt = Carbon::parse('2026-12-18 07:51:00', 'Asia/Kolkata');
        $reference = Carbon::parse('2026-12-18 07:52:06', 'Asia/Kolkata');

        $resolved = $this->resolver->resolveFromGmailMessage(
            ['internalDate' => (string) $internalAt->getTimestampMs()],
            ['date' => 'Sat, 6 Dec 2026 21:10:04 +0530'],
            $reference,
        );

        $this->assertSame('2026-12-18 07:51:00', $resolved->format('Y-m-d H:i:s'));
    }

    public function test_parses_recent_rfc_date_when_internal_date_missing(): void
    {
        $reference = Carbon::parse('2026-12-18 08:00:00', 'Asia/Kolkata');

        $resolved = $this->resolver->resolveFromGmailMessage(
            [],
            ['date' => 'Thu, 18 Dec 2026 07:45:00 +0530'],
            $reference,
        );

        $this->assertSame('2026-12-18 07:45:00', $resolved->format('Y-m-d H:i:s'));
    }

    public function test_clamps_stale_rfc_date_during_live_sync_to_reference(): void
    {
        $reference = Carbon::parse('2026-12-18 07:52:06', 'Asia/Kolkata');

        $resolved = $this->resolver->resolveFromGmailMessage(
            [],
            ['date' => 'Sat, 6 Dec 2026 21:10:04 +0530'],
            $reference,
        );

        $this->assertSame('2026-12-18 07:52:06', $resolved->format('Y-m-d H:i:s'));
    }

    public function test_allows_stale_rfc_date_during_historical_backfill(): void
    {
        $reference = Carbon::parse('2026-12-18 07:52:06', 'Asia/Kolkata');

        $resolved = $this->resolver->resolveFromGmailMessage(
            [],
            ['date' => 'Sat, 6 Dec 2026 21:10:04 +0530'],
            $reference,
            historicalBackfill: true,
        );

        $this->assertSame('2026-12-06 21:10:04', $resolved->format('Y-m-d H:i:s'));
    }

    public function test_normalizes_second_granularity_internal_date(): void
    {
        $internalAt = Carbon::parse('2026-12-18 07:51:00', 'Asia/Kolkata');

        $this->assertSame(
            $internalAt->getTimestampMs(),
            $this->resolver->extractInternalDateMilliseconds([
                'internalDate' => (string) $internalAt->getTimestamp(),
            ]),
        );
    }
}
