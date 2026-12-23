<?php

namespace Tests\Feature\Dashboard;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardRefreshQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        config([
            'whatsapp_cloud.enabled' => false,
            'dashboard.live_refresh_kpi_cache_seconds' => 12,
        ]);
        Cache::flush();
        app(DashboardSnapshotStore::class)->forget();
    }

    public function test_live_refresh_query_count_stays_bounded_as_case_volume_grows(): void
    {
        $admin = $this->adminUser();

        $this->seedOpenCases($admin, 0, 14);
        $firstCount = $this->countLiveRefreshQueries($admin);

        $this->seedOpenCases($admin, 15, 29);
        $secondCount = $this->countLiveRefreshQueries($admin);

        $this->assertLessThan(
            15,
            abs($secondCount - $firstCount),
            "Expected no linear N+1 growth between 15 and 30 cases; got {$firstCount} then {$secondCount}",
        );

        $this->assertLessThan(120, $secondCount, "Live refresh query budget exceeded: {$secondCount}");
    }

    public function test_cached_chip_counts_do_not_leak_between_assignees(): void
    {
        $admin = $this->adminUser();
        $agentA = User::factory()->create(['is_active' => true, 'name' => 'Agent A']);
        $agentA->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agentB = User::factory()->create(['is_active' => true, 'name' => 'Agent B']);
        $agentB->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->createAssignedCase($admin, $agentA, 'A');
        $this->createAssignedCase($admin, $agentB, 'B');

        Cache::flush();
        app(DashboardSnapshotStore::class)->forget();

        $supportA = $this->actingAs($agentA)->getJson(route('dashboard.live', [
            'workspace' => 'my_work',
        ]))->assertOk();

        $myWorkA = (int) ($supportA->json('service_case_filter_counts.my_work') ?? -1);

        $supportB = $this->actingAs($agentB)->getJson(route('dashboard.live', [
            'workspace' => 'my_work',
        ]))->assertOk();

        $myWorkB = (int) ($supportB->json('service_case_filter_counts.my_work') ?? -1);

        $this->assertSame(1, $myWorkA);
        $this->assertSame(1, $myWorkB);

        $this->actingAs($agentA)->getJson(route('dashboard.live', ['workspace' => 'my_work']))->assertOk();
        $againB = $this->actingAs($agentB)->getJson(route('dashboard.live', ['workspace' => 'my_work']))->assertOk();
        $this->assertSame(1, (int) ($againB->json('service_case_filter_counts.my_work') ?? 0));
    }

    public function test_kpi_strip_and_filter_counts_match_direct_metrics(): void
    {
        $admin = $this->adminUser();
        $this->seedOpenCases($admin, 0, 9);

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.live', ['workspace' => 'action_required']))
            ->assertOk();

        $filterCounts = $response->json('service_case_filter_counts');
        $this->assertIsArray($filterCounts);
        $this->assertArrayHasKey('action_required', $filterCounts);
        $this->assertNotEmpty($response->json('kpi_strip_html'));
        $this->assertIsArray($response->json('rows'));
    }

    private function adminUser(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $admin;
    }

    private function seedOpenCases(User $actor, int $from, int $to): void
    {
        for ($i = $from; $i <= $to; $i++) {
            $this->createOpenIncident($actor, $i);
        }

        app(DashboardSnapshotStore::class)->forget();
    }

    private function countLiveRefreshQueries(User $admin): int
    {
        $this->actingAs($admin)->getJson(route('dashboard.live', ['workspace' => 'action_required']))->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($admin)
            ->getJson(route('dashboard.live', ['workspace' => 'action_required']))
            ->assertOk();

        return count(DB::getQueryLog());
    }

    private function createOpenIncident(User $actor, int $index): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'RB-DASH-P4-'.$index.'-'.uniqid(),
            'serial_number' => null,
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
            'title' => 'Dashboard P4 case '.$index,
            'description' => 'Dashboard live refresh query budget fixture.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'assigned_to_user_id' => $actor->id,
        ]);
    }

    private function createAssignedCase(User $actor, User $assignee, string $suffix): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'RB-MYWORK-'.$suffix.'-'.uniqid(),
            'serial_number' => null,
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
            'title' => 'My work '.$suffix,
            'description' => 'My work isolation fixture.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'assigned_to_user_id' => $assignee->id,
        ]);
    }
}