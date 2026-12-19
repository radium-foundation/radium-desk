<?php

namespace Tests\Unit\Operations;

use App\Models\WhatsAppCloudMessage;
use App\Services\Operations\ProductionEveningHealthService;
use App\Services\Operations\ProductionWatchdogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ProductionEveningHealthWhatsAppUptimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 20:00:00', 'Asia/Kolkata'));
        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_whatsapp_summary_uses_meta_cloud_outbound_counts(): void
    {
        $start = now()->copy()->startOfDay();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid-out-1',
            'phone_number_id' => '555',
            'wa_id' => '919999999999',
            'customer_phone' => '919999999999',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Hello',
            'created_at' => $start->copy()->addHours(10),
            'is_auto_reply' => false,
        ]);
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid-ira-1',
            'phone_number_id' => '555',
            'wa_id' => '918888888888',
            'customer_phone' => '918888888888',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Ira reply',
            'created_at' => $start->copy()->addHours(11),
            'is_auto_reply' => true,
        ]);

        $summary = app(ProductionEveningHealthService::class)->build()['whatsapp_delivery'];

        $this->assertSame(2, $summary['sent']);
        $this->assertSame(1, $summary['ira_replies']);
    }

    public function test_uptime_summary_recovers_after_brief_total_outage(): void
    {
        $date = now()->toDateString();
        Cache::put('watchdog:uptime:'.$date, [
            'total' => 100,
            'degraded' => 100,
            'incidents' => 1,
            'last_healthy' => true,
        ], now()->addDay());

        $summary = app(ProductionWatchdogService::class)->todayUptimeSummary();

        $this->assertGreaterThan(0.0, $summary['uptime_percent']);
        $this->assertSame(1, $summary['downtime_incidents']);
    }
}