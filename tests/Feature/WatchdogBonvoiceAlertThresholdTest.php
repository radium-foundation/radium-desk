<?php

namespace Tests\Feature;

use App\Data\Operations\ProductionCriticalAlert;
use App\Models\BonvoiceWebhookLog;
use App\Services\Operations\ProductionWatchdogService;
use App\Services\Operations\WatchdogCriticalAlertGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WatchdogBonvoiceAlertThresholdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['localhost/*' => Http::response('OK', 200)]);
        WatchdogCriticalAlertGate::clearDurableForTests();
        Carbon::setTestNow(Carbon::parse('2026-12-15 11:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        WatchdogCriticalAlertGate::clearDurableForTests();

        parent::tearDown();
    }

    public function test_watchdog_hygiene_and_schedule_defaults(): void
    {
        $this->assertTrue((bool) config('ira.watchdog.bonvoice_hygiene_enabled'));
        $this->assertTrue((bool) config('ira.watchdog.dead_letter_hygiene_enabled'));
        $this->assertTrue((bool) config('ira.watchdog.radiumbox_hygiene_enabled'));
        $this->assertSame(5, (int) config('ira.watchdog.bonvoice_failure_threshold'));
        $this->assertSame(15, (int) config('ira.watchdog.bonvoice_failure_window_minutes'));
        $this->assertSame(60, (int) config('ira.watchdog.bonvoice_alert_cooldown_minutes'));
        $this->assertFalse((bool) config('ira.communication.daily_briefing_enabled'));
        $this->assertSame('10:15', config('ira.communication.owner_morning_report_time'));
        $this->assertFalse((bool) config('agent_performance_telegram.owner_compact_mode'));
    }

    public function test_one_to_four_failures_do_not_raise_a_critical_alert(): void
    {
        $this->seedFailures(4, now());

        $this->assertSame([], $this->bonvoiceAlerts());
    }

    public function test_five_failures_inside_the_window_alert_once_and_cooldown_holds_count_changes(): void
    {
        $this->seedFailures(5, now());

        $alerts = $this->bonvoiceAlerts();
        $this->assertCount(1, $alerts);
        $this->assertSame(5, $alerts[0]->affectedCount);
        $this->assertStringContainsString('last 15 minutes', $alerts[0]->message);

        $gate = app(WatchdogCriticalAlertGate::class);
        $this->assertTrue($gate->shouldNotify($alerts[0]));
        $gate->markNotified($alerts[0]);

        $this->seedFailures(1, now()->copy());
        $updated = $this->bonvoiceAlerts();
        $this->assertSame(6, $updated[0]->affectedCount);
        $this->assertFalse($gate->shouldNotify($updated[0]));

        Carbon::setTestNow(now()->copy()->addMinutes(61));
        $this->seedFailures(6, now()->copy());
        $later = $this->bonvoiceAlerts();
        $this->assertCount(1, $later);
        $this->assertSame(6, $later[0]->affectedCount);
        $this->assertTrue($gate->shouldNotify($later[0]));
    }

    public function test_failures_older_than_the_window_do_not_alert(): void
    {
        $this->seedFailures(6, now()->subMinutes(20));

        $this->assertSame([], $this->bonvoiceAlerts());
    }

    private function seedFailures(int $count, Carbon $receivedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            BonvoiceWebhookLog::query()->create([
                'event_type' => '2:FAILED',
                'payload' => [
                    'Status' => 'FAILED',
                    'callType' => '2',
                    'callID' => 'call-'.$receivedAt->timestamp.'-'.$i.'-'.uniqid(),
                ],
                'processing_status' => BonvoiceWebhookLog::STATUS_FAILED,
                'processing_error' => 'upstream timeout',
                'received_at' => $receivedAt,
            ]);
        }
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function bonvoiceAlerts(): array
    {
        return array_values(array_filter(
            app(ProductionWatchdogService::class)->collectCriticalAlerts(),
            fn ($alert) => $alert->key === 'bonvoice:webhook_failures',
        ));
    }
}
