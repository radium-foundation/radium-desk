<?php

namespace Tests\Feature\Dashboard;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\PerformancePeriod;
use App\Enums\WaitingReason;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\Order;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Dashboard\DashboardClassificationIndex;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\DashboardPersonalizationService;
use App\Services\IncidentReferenceService;
use App\Services\Operations\IraOwnerIntelligenceService;
use App\Services\Operations\TeamPerformanceMetricsService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class P30134DashboardAndOwnerMemoryParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();
        config(['dashboard.snapshot_cache_enabled' => false]);
        app(DashboardSnapshotStore::class)->forget();
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_lean_snapshot_omits_waiting_metadata_and_keeps_queue_counts(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $incident = $this->createOpenCase($admin, 'RD-LEAN-META', 'SN-LEAN-META');

        IncidentWaitingState::query()->create([
            'incident_id' => $incident->id,
            'waiting_reason' => WaitingReason::SerialNumber,
            'started_at' => now()->subHour(),
            'sla_paused' => true,
            'next_action_at' => now()->subMinute(),
            'metadata' => ['blob' => str_repeat('m', 4000)],
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $loaded = app(DashboardClassificationIndex::class)->loadLeanIncidents()->firstWhere('id', $incident->id);
        $waiting = $loaded?->activeWaitingState;

        $this->assertNotNull($waiting);
        $this->assertFalse(array_key_exists('metadata', $waiting->getAttributes()));
        $this->assertTrue((bool) $waiting->sla_paused);
        $this->assertFalse(array_key_exists('description', $loaded->getAttributes()));

        $snapshot = app(DashboardSnapshotStore::class)->get();
        $this->assertSame(1, $snapshot->activeIncidents()->count());
        $this->assertSame(
            $snapshot->queueCounts()[DashboardPersonalizationService::QUEUE_WAITING_CUSTOMER] ?? null,
            $snapshot->incidentsForQueue(DashboardPersonalizationService::QUEUE_WAITING_CUSTOMER)->count(),
        );
    }

    public function test_kpis_only_keeps_counts_and_does_not_render_rows(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->createOpenCase($admin, 'RD-KPI-1', 'SN-KPI-1');
        $this->createOpenCase($admin, 'RD-KPI-2', 'SN-KPI-2');

        $response = $this->actingAs($admin)->getJson(route('dashboard.live', [
            'queue' => DashboardPersonalizationService::QUEUE_ACTION_REQUIRED,
            'kpis_only' => 1,
        ]));

        $response->assertOk()
            ->assertJsonPath('kpis_only', true)
            ->assertJsonPath('rows', [])
            ->assertJsonPath('service_cases_empty_html', '');

        $this->assertStringNotContainsString('service-case-row-', (string) $response->getContent());
        $this->assertIsArray($response->json('service_case_filter_counts'));
        $this->assertArrayHasKey('action_required', $response->json('service_case_filter_counts'));
    }

    public function test_pending_escalation_count_matches_active_distinct_incidents(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $active = $this->createOpenCase($admin, 'RD-ESC-1', 'SN-ESC-1');
        $closed = $this->createOpenCase($admin, 'RD-ESC-2', 'SN-ESC-2');
        $closed->forceFill(['status' => IncidentStatus::Closed])->saveQuietly();
        $deleted = $this->createOpenCase($admin, 'RD-ESC-3', 'SN-ESC-3');

        foreach ([$active->id, $active->id, $active->id, $closed->id, $deleted->id] as $incidentId) {
            AuditLog::query()->create([
                'user_id' => $admin->id,
                'event' => 'service_case.escalated',
                'auditable_type' => Incident::class,
                'auditable_id' => $incidentId,
                'old_values' => ['status' => 'open'],
                'new_values' => ['status' => 'open'],
            ]);
        }

        $deleted->delete();

        $report = app(IraOwnerIntelligenceService::class)->buildEveningReport(now());

        $this->assertSame(1, $report->operations['escalations_pending']);
    }

    public function test_team_metrics_sum_sessions_without_hydrating_rows_or_per_user_finds(): void
    {
        $agent = User::factory()->create(['is_active' => true, 'name' => 'Parity Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        foreach ([2, 5, 7] as $handled) {
            WorkSession::query()->create([
                'user_id' => $agent->id,
                'work_date' => now()->toDateString(),
                'login_at' => now()->subHours(2),
                'cases_handled_count' => $handled,
                'communication_events_count' => 3,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $metrics = app(TeamPerformanceMetricsService::class)->teamMetrics(PerformancePeriod::Today, null, null, now());
        $queries = collect(DB::getQueryLog())->pluck('query');

        DB::disableQueryLog();

        $agentMetrics = collect($metrics)->firstWhere('userId', $agent->id);

        $this->assertNotNull($agentMetrics);
        $this->assertSame(14, $agentMetrics->customerWork['cases_handled']);
        $this->assertSame(9, $agentMetrics->customerWork['customer_communications']);
        $this->assertTrue($queries->contains(
            fn (string $query): bool => str_contains(strtolower($query), 'sum(cases_handled_count)')
                && str_contains(strtolower($query), 'work_sessions'),
        ), 'Customer-work totals must be aggregated in SQL instead of hydrating every session in the range.');
    }

    public function test_evening_people_section_does_not_find_users_one_by_one(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'name' => 'Owner Admin']);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $agent = User::factory()->create(['is_active' => true, 'name' => 'People Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->createOpenCase($admin, 'RD-PEOPLE-1', 'SN-PEOPLE-1');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $report = app(IraOwnerIntelligenceService::class)->buildEveningReport(now());
        $queries = collect(DB::getQueryLog())->pluck('query');

        DB::disableQueryLog();

        $this->assertSame('evening', $report->period);
        $this->assertArrayHasKey('highlights', $report->people);
        $this->assertFalse($queries->contains(
            fn (string $query): bool => preg_match('/where ["`]?users["`]?\.["`]?id["`]? = \?/i', $query) === 1,
        ));
    }

    private function createOpenCase(User $actor, string $orderId, string $serial): Incident
    {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'customer_name' => 'Parity Customer',
            'serial_number' => $serial,
            'product_name' => 'MFS110',
            'device_model' => 'MFS110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => $orderId,
            'description' => $orderId,
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }
}
