<?php

namespace Tests\Unit\Operations;

use App\Data\Operations\IraMorningBriefing;
use App\Data\Operations\IraOperationalRecommendation;
use App\Data\Operations\IraOperationalRisk;
use App\Data\Operations\IraOperationalSnapshotData;
use App\Enums\AI\AIRiskLevel;
use App\Enums\IraRiskCategory;
use App\Models\Order;
use App\Services\Operations\IraBriefingFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class IraBriefingFormatterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_briefing_separates_critical_vs_monitoring(): void
    {
        $briefing = $this->makeBriefing(
            operations: [
                'action_required' => 3,
                'attention' => 0,
                'scheduled' => 0,
                'waiting' => 14,
                'overdue' => 3,
                'warning' => 14,
                'open_cases' => 33,
            ],
            risks: [
                new IraOperationalRisk(
                    key: 'customer.sla_danger',
                    title: 'SLA Breach Risk',
                    category: IraRiskCategory::Customer,
                    severity: AIRiskLevel::High,
                    message: 'Cases risk SLA breach.',
                    context: ['overdue' => 3, 'warning' => 14],
                ),
            ],
        );

        $formatted = app(IraBriefingFormatter::class)->format($briefing);

        $this->assertSame(3, $formatted->criticalRiskCount);
        $this->assertSame(14, $formatted->monitoringRiskCount);
        $this->assertStringContainsString('3 cases require action', implode("\n", $formatted->attentionLines));
        $this->assertStringContainsString('14 being monitored', implode("\n", $formatted->attentionLines));
        $this->assertStringNotContainsString('SLA risks', $formatted->telegramMessage);
    }

    public function test_empty_presence_does_not_show_misleading_zero_active(): void
    {
        $briefing = $this->makeBriefing(
            team: [
                'available' => 0,
                'leave' => 0,
                'total_members' => 1,
                'average_active_seconds' => 0,
            ],
        );

        $formatted = app(IraBriefingFormatter::class)->format($briefing);

        $this->assertTrue($formatted->teamPresenceCollecting);
        $this->assertSame(['Presence data collecting'], $formatted->teamLines);
        $this->assertStringContainsString('Presence data collecting', $formatted->telegramMessage);
        $this->assertStringNotContainsString('0 active', $formatted->telegramMessage);
        $this->assertStringNotContainsString('Working Now: 0', $formatted->telegramMessage);
    }

    public function test_correct_greeting_by_time(): void
    {
        $formatter = app(IraBriefingFormatter::class);
        config(['app.timezone' => 'Asia/Kolkata']);

        Carbon::setTestNow(Carbon::parse('2026-07-05 08:00:00', 'Asia/Kolkata'));
        $this->assertSame('Good morning Ravi.', $formatter->greeting('Ravi'));

        Carbon::setTestNow(Carbon::parse('2026-07-05 14:00:00', 'Asia/Kolkata'));
        $this->assertSame('Good afternoon Ravi.', $formatter->greeting('Ravi'));

        Carbon::setTestNow(Carbon::parse('2026-07-05 19:00:00', 'Asia/Kolkata'));
        $this->assertSame('Good evening Ravi.', $formatter->greeting('Ravi'));
    }

    public function test_recommendation_included_with_customer_priority(): void
    {
        $briefing = $this->makeBriefing(
            recommendations: [
                new IraOperationalRecommendation(
                    key: 'capacity.assign.1',
                    message: 'Agent has capacity.',
                ),
                new IraOperationalRecommendation(
                    key: 'waiting.send_reminders',
                    message: 'Waiting customers older than 7 days should receive a reminder (4 case(s)).',
                ),
            ],
        );

        $formatted = app(IraBriefingFormatter::class)->format($briefing);

        $this->assertSame('Follow up on long-waiting customers.', $formatted->suggestion);
        $this->assertStringNotContainsString('💡 Ira Suggestion', $formatted->telegramMessage);
        $this->assertStringNotContainsString('Follow up on long-waiting customers.', $formatted->telegramMessage);
    }

    public function test_telegram_message_stays_concise(): void
    {
        $briefing = $this->makeBriefing(
            operations: [
                'action_required' => 33,
                'attention' => 5,
                'scheduled' => 0,
                'waiting' => 132,
                'overdue' => 3,
                'warning' => 14,
                'open_cases' => 33,
            ],
            team: [
                'available' => 4,
                'leave' => 0,
                'total_members' => 4,
                'average_active_seconds' => 3600,
            ],
            recommendations: [
                new IraOperationalRecommendation(
                    key: 'trend.product.FM220',
                    message: 'FM220 support requests increased 40% this week.',
                    context: ['prefix' => 'FM220'],
                ),
            ],
        );

        $formatted = app(IraBriefingFormatter::class)->format($briefing, 'Ravi');

        $this->assertLessThanOrEqual(900, strlen($formatted->telegramMessage));
        $this->assertStringContainsString('📊 Operations', $formatted->telegramMessage);
        $this->assertStringContainsString('👥 Team', $formatted->telegramMessage);
        $this->assertStringContainsString('⚠️ Attention', $formatted->telegramMessage);
        $this->assertSame('Review FM220 pending cases first.', $formatted->suggestion);
        $this->assertStringNotContainsString('💡 Ira Suggestion', $formatted->telegramMessage);
        $this->assertLessThanOrEqual(3, count($formatted->attentionLines));
    }

    public function test_morning_telegram_briefing_includes_previous_day_awo_and_drops_removed_lines(): void
    {
        config([
            'app.timezone' => 'Asia/Kolkata',
            'operations_aw_orders.daily_telegram.report_timezone' => 'Asia/Kolkata',
        ]);
        $at = Carbon::parse('2026-12-09 08:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($at);

        $this->seedAwOrder('2026-12-08 11:15:00', 'AW-08-12-26-01');
        $this->seedAwOrder('2026-12-08 18:40:00', 'AW-08-12-26-02');
        $this->seedAwOrder('2026-12-09 07:05:00', 'AW-09-12-26-01');
        $this->seedAwOrder('2026-12-08 12:00:00', 'RD-08-12-26-01');

        $briefing = $this->makeBriefing(
            operations: [
                'action_required' => 6,
                'scheduled_today' => 4,
                'attention' => 0,
                'waiting' => 9,
                'overdue' => 5,
                'warning' => 2,
            ],
            team: [
                'available' => 3,
                'leave' => 1,
                'total_members' => 4,
                'average_active_seconds' => 3600,
            ],
            risks: [
                new IraOperationalRisk(
                    key: 'team.review_load',
                    title: 'Review load',
                    category: IraRiskCategory::Team,
                    severity: AIRiskLevel::Medium,
                    message: 'Two cases should be reviewed.',
                ),
            ],
            recommendations: [
                new IraOperationalRecommendation(
                    key: 'waiting.send_reminders',
                    message: 'Waiting customers older than 7 days should receive a reminder (4 case(s)).',
                ),
            ],
        );

        $formatted = app(IraBriefingFormatter::class)->format($briefing, 'Ravi', $at);
        $message = $formatted->telegramMessage;

        $this->assertStringContainsString("Good morning Ravi.\n\n📊 Operations", $message);
        $this->assertStringContainsString('Ready Queue: 6', $message);
        $this->assertStringContainsString('Scheduled Today: 4', $message);
        $this->assertStringContainsString('AWO: 2 (08 Dec)', $message);
        $this->assertStringContainsString('AWOC: 0 (08 Dec)', $message);
        $awoPos = strpos($message, 'AWO:');
        $awocPos = strpos($message, 'AWOC:');
        $this->assertNotFalse($awoPos);
        $this->assertNotFalse($awocPos);
        $this->assertGreaterThan($awoPos, $awocPos);
        $this->assertStringContainsString('Working Now: 3', $message);
        $this->assertStringContainsString('On Leave: 1', $message);
        $this->assertStringContainsString('2 being monitored', $message);
        $this->assertStringContainsString('1 should review', $message);
        $this->assertStringNotContainsString('Customer Waiting', $message);
        $this->assertStringNotContainsString('cases require action', $message);
        $this->assertStringNotContainsString('cases need action today', $message);
        $this->assertStringNotContainsString('require action', $message);
        $this->assertStringNotContainsString('waiting customer follow-up', $message);
        $this->assertStringNotContainsString('Ira Suggestion', $message);
        $this->assertSame('Follow up on long-waiting customers.', $formatted->suggestion);
        $this->assertStringContainsString('Customer Waiting: 9', implode("\n", $formatted->operationsLines));
        $this->assertStringContainsString('5 cases require action', implode("\n", $formatted->attentionLines));
    }

    public function test_telegram_attention_section_is_omitted_when_monitoring_and_review_are_zero(): void
    {
        config([
            'app.timezone' => 'Asia/Kolkata',
            'operations_aw_orders.daily_telegram.report_timezone' => 'Asia/Kolkata',
        ]);
        $at = Carbon::parse('2026-12-09 08:00:00', 'Asia/Kolkata');

        $briefing = $this->makeBriefing(
            operations: [
                'action_required' => 4,
                'scheduled_today' => 1,
                'waiting' => 7,
                'overdue' => 3,
                'warning' => 0,
                'attention' => 0,
            ],
            team: [
                'available' => 2,
                'leave' => 0,
                'total_members' => 2,
                'average_active_seconds' => 1800,
            ],
        );

        $message = app(IraBriefingFormatter::class)->format($briefing, 'Ravi', $at)->telegramMessage;

        $this->assertStringNotContainsString('⚠️ Attention', $message);
        $this->assertStringNotContainsString('being monitored', $message);
        $this->assertStringNotContainsString('should review', $message);
        $this->assertStringNotContainsString('cases require action', $message);
        $this->assertStringNotContainsString('waiting customer follow-up', $message);
        $this->assertStringContainsString('Ready Queue: 4', $message);
        $this->assertStringContainsString('AWO: 0 (08 Dec)', $message);
        $this->assertStringContainsString('AWOC: 0 (08 Dec)', $message);
        $this->assertStringContainsString('Working Now: 2', $message);
        $this->assertStringContainsString('On Leave: 0', $message);
    }

    /**
     * @param  array<string, int|float|null>  $operations
     * @param  array<string, int|float|null>  $team
     * @param  list<IraOperationalRisk>  $risks
     * @param  list<IraOperationalRecommendation>  $recommendations
     */
    private function makeBriefing(
        array $operations = [],
        array $team = [],
        array $risks = [],
        array $recommendations = [],
    ): IraMorningBriefing {
        return new IraMorningBriefing(
            greeting: 'Good morning.',
            summary: 'Operations look healthy today.',
            healthStatus: 'healthy',
            highlights: [],
            risks: $risks,
            recommendations: $recommendations,
            snapshot: new IraOperationalSnapshotData(
                date: '2026-12-09',
                operations: array_merge([
                    'open_cases' => 0,
                    'scheduled' => 0,
                    'waiting' => 0,
                    'overdue' => 0,
                    'warning' => 0,
                    'action_required' => 0,
                    'attention' => 0,
                ], $operations),
                team: array_merge([
                    'available' => 0,
                    'leave' => 0,
                    'total_members' => 0,
                    'average_active_seconds' => 0,
                ], $team),
                performance: ['completed_cases' => 0],
            ),
        );
    }

    private function seedAwOrder(string $createdAtIst, string $transactionId): void
    {
        $order = new Order([
            'order_id' => 'RD-'.$transactionId,
            'serial_number' => 'SN-'.$transactionId,
            'product_name' => 'Device',
            'device_model' => 'Model',
            'transaction_id' => $transactionId,
        ]);
        $order->created_at = Carbon::parse($createdAtIst, 'Asia/Kolkata');
        $order->save();
    }
}
