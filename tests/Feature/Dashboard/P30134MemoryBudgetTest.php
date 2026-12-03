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
use Tests\TestCase;

/**
 * Isolated-process peak measurements for P-30-134.
 * Run one method per PHP process so memory_get_peak_usage is not shared.
 */
class P30134MemoryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const INCIDENT_COUNT = 350;

    private const METADATA_BYTES = 49152;

    protected function setUp(): void
    {
        parent::setUp();

        ini_set('memory_limit', '128M');

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();
        config(['dashboard.snapshot_cache_enabled' => false]);
        app(DashboardSnapshotStore::class)->forget();
        Carbon::setTestNow(Carbon::parse('2026-12-03 20:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_dashboard_snapshot_peak(): void
    {
        $admin = $this->admin();
        $this->seedActiveCases($admin, self::INCIDENT_COUNT);
        $this->measure('dashboard_snapshot', function (): void {
            $snapshot = app(DashboardSnapshotStore::class)->get();
            $this->assertGreaterThan(0, $snapshot->activeIncidents()->count());
        });
    }

    public function test_dashboard_kpis_only_peak(): void
    {
        $admin = $this->admin();
        $this->seedActiveCases($admin, self::INCIDENT_COUNT);

        $this->measure('dashboard_kpis_only', function () use ($admin): void {
            $response = $this->actingAs($admin)->getJson(route('dashboard.live', [
                'queue' => DashboardPersonalizationService::QUEUE_ACTION_REQUIRED,
                'kpis_only' => 1,
            ]));

            $response->assertOk();
            $this->assertSame([], $response->json('rows'));
        });
    }

    public function test_dashboard_normal_response_peak(): void
    {
        $admin = $this->admin();
        $this->seedActiveCases($admin, self::INCIDENT_COUNT);

        $this->measure('dashboard_normal_response', function () use ($admin): void {
            $response = $this->actingAs($admin)->getJson(route('dashboard.live', [
                'queue' => DashboardPersonalizationService::QUEUE_ACTION_REQUIRED,
            ]));

            $response->assertOk();
            $this->assertIsArray($response->json('rows'));
        });
    }

    public function test_morning_owner_intelligence_peak(): void
    {
        $admin = $this->admin();
        $this->seedActiveCases($admin, self::INCIDENT_COUNT);
        $this->seedEscalationHistory($admin, 4000);

        $this->measure('owner_morning_report', function (): void {
            $report = app(IraOwnerIntelligenceService::class)->buildMorningReport(now());
            $this->assertSame('morning', $report->period);
            $this->assertArrayHasKey('escalations_pending', $report->operations);
        });
    }

    public function test_evening_owner_intelligence_peak(): void
    {
        $admin = $this->admin();
        $agent = User::factory()->create(['is_active' => true, 'name' => 'Memory Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->seedActiveCases($admin, self::INCIDENT_COUNT);
        $this->seedEscalationHistory($admin, 4000);
        $this->seedSessions($agent, 800);

        $this->measure('owner_evening_report', function (): void {
            $report = app(IraOwnerIntelligenceService::class)->buildEveningReport(now());
            $this->assertSame('evening', $report->period);
        });
    }

    public function test_pending_escalation_and_team_metrics_peak(): void
    {
        $admin = $this->admin();
        $agent = User::factory()->create(['is_active' => true, 'name' => 'Metrics Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->seedActiveCases($admin, 200);
        $this->seedEscalationHistory($admin, 4000);
        $this->seedSessions($agent, 800);

        $this->measure('pending_escalation_and_team_metrics', function (): void {
            $report = app(IraOwnerIntelligenceService::class)->buildEveningReport(now());
            $metrics = app(TeamPerformanceMetricsService::class)->teamMetrics(PerformancePeriod::Today, null, null, now());

            $this->assertGreaterThanOrEqual(0, $report->operations['escalations_pending']);
            $this->assertNotSame([], $metrics);
        });
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['is_active' => true, 'name' => 'Memory Admin']);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $admin;
    }

    private function seedActiveCases(User $actor, int $count): void
    {
        $metadata = str_repeat('m', self::METADATA_BYTES);
        $description = str_repeat('d', self::METADATA_BYTES);

        for ($index = 1; $index <= $count; $index++) {
            $order = Order::query()->create([
                'order_id' => 'RD-MEM-'.$index,
                'customer_name' => 'Memory Customer '.$index,
                'serial_number' => 'SN-MEM-'.$index,
                'product_name' => 'MFS110',
                'device_model' => 'MFS110',
                'status' => 'active',
                'created_by' => $actor->id,
            ]);

            $incident = Incident::query()->create([
                'order_id' => $order->id,
                'reference_no' => app(IncidentReferenceService::class)->generate(),
                'category' => 'General',
                'source' => IncidentSource::Call,
                'title' => 'Memory case '.$index,
                'description' => $description,
                'status' => IncidentStatus::Open,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            IncidentWaitingState::query()->create([
                'incident_id' => $incident->id,
                'waiting_reason' => WaitingReason::SerialNumber,
                'started_at' => now()->subHour(),
                'sla_paused' => false,
                'metadata' => ['blob' => $metadata],
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
        }
    }

    private function seedEscalationHistory(User $actor, int $rows): void
    {
        $incidentId = Incident::query()->value('id');
        $now = now()->toDateTimeString();
        $batch = [];

        for ($index = 1; $index <= $rows; $index++) {
            $batch[] = [
                'user_id' => $actor->id,
                'event' => 'service_case.escalated',
                'auditable_type' => Incident::class,
                'auditable_id' => $incidentId,
                'old_values' => json_encode(['status' => 'open']),
                'new_values' => json_encode(['status' => 'open']),
                'created_at' => $now,
            ];

            if (count($batch) === 500) {
                AuditLog::query()->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            AuditLog::query()->insert($batch);
        }
    }

    private function seedSessions(User $user, int $count): void
    {
        $batch = [];
        $now = now()->toDateTimeString();

        for ($index = 1; $index <= $count; $index++) {
            $batch[] = [
                'user_id' => $user->id,
                'work_date' => now()->toDateString(),
                'login_at' => $now,
                'cases_handled_count' => 1,
                'communication_events_count' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($batch) === 500) {
                WorkSession::query()->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            WorkSession::query()->insert($batch);
        }
    }

    private function measure(string $scenario, callable $work): void
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage(true);

        $work();

        $peak = memory_get_peak_usage(true);
        $mb = round($peak / 1048576, 2);
        $beforeMb = round($before / 1048576, 2);

        fwrite(STDOUT, sprintf(
            "MEASURE scenario=%s peak_mb=%s usage_before_mb=%s memory_limit=%s isolated_process=1\n",
            $scenario,
            $mb,
            $beforeMb,
            ini_get('memory_limit'),
        ));

        $this->assertGreaterThan(0, $peak);
    }
}
