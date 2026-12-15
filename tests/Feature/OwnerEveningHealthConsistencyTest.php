<?php

namespace Tests\Feature;

use App\Data\Operations\IraOperationalSnapshotData;
use App\Data\Operations\IraOwnerReportData;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Operations\IraOwnerReportFormatter;
use App\Services\Operations\ProductionEveningHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerEveningHealthConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 20:00:00', 'Asia/Kolkata'));
        config([
            'infrastructure.queue_worker_mode' => 'dedicated_cron',
            'radiumbox.enabled' => true,
        ]);
        Cache::forget('operations:radiumbox-health');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_queue_and_radiumbox_lines_separate_recent_failures_from_history(): void
    {
        $actor = User::factory()->create();

        Order::query()->create([
            'order_id' => 'RD-RB-OLD',
            'customer_name' => 'Old sync',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
            'radiumbox_sync_status' => RadiumBoxEnrichmentSyncStatus::Failed,
            'radiumbox_last_sync_at' => now()->subDays(40),
        ]);
        Order::query()->create([
            'order_id' => 'RD-RB-TODAY',
            'customer_name' => 'Fresh sync',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
            'radiumbox_sync_status' => RadiumBoxEnrichmentSyncStatus::Failed,
            'radiumbox_last_sync_at' => now()->subHours(2),
        ]);

        Cache::put(
            'infrastructure:integration:radiumbox:stats:'.now()->format('Y-m-d'),
            [
                'attempts' => 10,
                'successes' => 10,
                'failures' => 0,
                'manual_retries' => 0,
                'scheduler_recoveries' => 0,
            ],
            now()->endOfDay(),
        );
        Cache::forget('operations:radiumbox-health');

        DB::table('failed_jobs')->insert([
            'uuid' => 'archived-dead-letter-0001',
            'connection' => 'redis',
            'queue' => 'critical',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\RadiumBoxOrderEnrichmentJob',
                'data' => ['command' => ''],
            ], JSON_THROW_ON_ERROR),
            'exception' => 'old failure',
            'failed_at' => now()->subDays(40),
        ]);

        $health = app(ProductionEveningHealthService::class)->build();

        $this->assertSame(0, $health['queue_health']['actionable_failed']);
        $this->assertSame(1, $health['queue_health']['archived_dead_letter']);
        $this->assertSame('Healthy', $health['queue_health']['status']);
        $this->assertSame(1, $health['radiumbox']['failed_syncs']);
        $this->assertSame(1, $health['radiumbox']['historical_failed_syncs']);
        $this->assertSame(100.0, $health['radiumbox']['success_rate_24h']);

        $line = app(IraOwnerReportFormatter::class)->formatTelegramMessages(
            new IraOwnerReportData(
                date: '2026-12-15',
                period: 'evening',
                team: [
                    'present' => [],
                    'absent' => [],
                    'on_leave' => [],
                    'late_arrivals' => [],
                    'pending_leave_approvals' => 0,
                    'pending_leave_requesters' => [],
                ],
                operations: [
                    'open_cases' => 0,
                    'sla_overdue' => 0,
                    'sla_warning' => 0,
                    'overdue_cases' => 0,
                    'escalations_pending' => 0,
                    'unassigned_important' => 0,
                    'waiting_customers' => 0,
                    'cases_created' => 0,
                    'cases_closed' => 0,
                    'escalated_today' => 0,
                ],
                previousDay: ['unresolved_carry_forward' => 0, 'critical_events' => []],
                attendance: [
                    'on_time_logins' => 0,
                    'late_logins' => 0,
                    'manual_logouts' => 0,
                    'timeout_events' => 0,
                    'extra_working_members' => [],
                    'away_timeout_members' => [],
                ],
                people: ['highlights' => [], 'bottlenecks' => []],
                snapshot: new IraOperationalSnapshotData(
                    date: '2026-12-15',
                    operations: [],
                    team: [],
                    performance: [],
                ),
                systemHealth: $health,
            ),
            'Ravi',
        );

        $body = implode("\n", $line);
        $this->assertCount(1, $line);
        $this->assertStringContainsString('Queue: Healthy (0 failed in 48h · 1 archived dead-letter)', $body);
        $this->assertStringContainsString('RadiumBox: 1 failed (24h), 100.0% success (24h) · 1 historical', $body);
        $this->assertStringNotContainsString('Queue: Failed', $body);
    }
}
