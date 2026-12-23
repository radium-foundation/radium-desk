<?php

namespace Tests\Unit\Inbox;

use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxAcknowledgmentDetector;
use App\Services\Inbox\WhatsAppInboundNeedsReplyNoiseFilter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InboxAcknowledgmentDetectorRequestScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_closing_ack_preload_is_visible_to_noise_filter_in_same_request(): void
    {
        $waId = '919900011122';
        $inboundAt = Carbon::parse('2026-12-20 10:00:00');
        $outboundAt = Carbon::parse('2026-12-20 09:30:00');

        WhatsAppCloudMessage::query()->create([
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9900011122',
            'wamid' => 'wamid-out-1',
            'direction' => 'outbound',
            'is_auto_reply' => false,
            'message_type' => 'text',
            'body' => 'We can help with that',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => $outboundAt,
        ]);

        $inbound = WhatsAppCloudMessage::query()->create([
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9900011122',
            'wamid' => 'wamid-in-1',
            'direction' => 'inbound',
            'is_auto_reply' => false,
            'message_type' => 'text',
            'body' => 'thanks',
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => $inboundAt,
        ]);

        $detector = app(InboxAcknowledgmentDetector::class);
        $filter = app(WhatsAppInboundNeedsReplyNoiseFilter::class);

        $this->assertSame($detector, $this->detectorFromFilter($filter));

        $detector->preloadWhatsAppHumanOutboundsForWaIds([$waId]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $filter->isNeedsReplyActionable($inbound);

        $existsQueries = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains(strtolower($q['query']), 'exists'))
            ->count();

        $this->assertSame(
            0,
            $existsQueries,
            'Preload on the shared request-scoped detector must prevent per-message EXISTS SQL.',
        );
    }

    private function detectorFromFilter(WhatsAppInboundNeedsReplyNoiseFilter $filter): InboxAcknowledgmentDetector
    {
        $reflection = new \ReflectionClass($filter);
        $property = $reflection->getProperty('acknowledgmentDetector');
        $property->setAccessible(true);

        /** @var InboxAcknowledgmentDetector $detector */
        $detector = $property->getValue($filter);

        return $detector;
    }
}