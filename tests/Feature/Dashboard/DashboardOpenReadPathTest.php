<?php

namespace Tests\Feature\Dashboard;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Jobs\Dashboard\RefreshDashboardAuditLogCountJob;
use App\Jobs\HardwareFulfilment\RefreshHardwareDashboardChipCountJob;
use App\Jobs\IncomingEmail\RefreshIncomingEmailDashboardWidgetJob;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Dashboard\OperatorDashboardCache;
use App\Services\DashboardService;
use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use App\Services\IncidentReferenceService;
use App\Services\IncomingEmail\IncomingEmailIntakeCounterService;
use App\Support\HardwareFulfilment\HardwareFulfilmentNavigation;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardOpenReadPathTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        config([
            'inbound_email.enabled' => true,
            'commercial_state.enabled' => true,
            'dashboard.hardware_counts_ttl_seconds' => 30,
        ]);
    }

    public function test_dashboard_open_and_live_serve_last_known_counts_without_synchronous_recompute(): void
    {
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        Cache::put(HardwareDashboardCountsCache::SCOPE_COUNTS_LAST_KNOWN_KEY, [
            'active' => 1706,
            'shipped' => 4,
        ], 3600);
        Cache::put(IncomingEmailIntakeCounterService::DASHBOARD_WIDGET_LAST_KNOWN_KEY, [
            'title' => 'Email Intake',
            'subtitle' => 'Needs Attention',
            'needs_attention' => 14972,
            'severity' => 'red',
            'url' => '/admin/incoming-emails?queue=needs_human',
            'hover' => [
                'needs_attention' => [
                    ['label' => 'Sales', 'count' => 14926],
                    ['label' => 'Orders', 'count' => 46],
                    ['label' => 'Priority', 'count' => 0],
                ],
                'ignored' => [
                    ['label' => 'Promotions', 'count' => 0],
                    ['label' => 'Spam', 'count' => 0],
                    ['label' => 'Completed Automatically', 'count' => 0],
                ],
            ],
        ], 3600);
        Cache::put(OperatorDashboardCache::AUDIT_LOG_COUNT_LAST_KNOWN_KEY, 2382554, 3600);

        Bus::fake();

        $dashboardQueries = $this->capturedQueries(function () use ($superAdmin): void {
            $this->actingAs($superAdmin)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertSee('(1706)', false)
                ->assertSee('14,972', false)
                ->assertSee('data-email-intake-kpi', false);
        });

        $liveQueries = $this->capturedQueries(function () use ($superAdmin): void {
            $this->actingAs($superAdmin)
                ->getJson(route('dashboard.live', ['kpis_only' => 1, 'membership' => 1]))
                ->assertOk()
                ->assertJsonPath('service_case_filter_counts.hardware', 1706)
                ->assertSee('14,972', false);
        });

        foreach ([$dashboardQueries, $liveQueries] as $queries) {
            $this->assertSame(0, $this->countMatching($queries, 'ord_block'), 'Hardware chip must not scan workspaceTotal().');
            $this->assertSame(0, $this->countMatching($queries, 'incoming_email_messages'), 'Email Intake must not load the needs-review population.');
            $this->assertSame(
                0,
                collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'audit_logs') && str_contains($sql, 'count('))->count(),
                'Dashboard render must not COUNT audit_logs.',
            );
        }

        Bus::assertDispatchedAfterResponse(RefreshHardwareDashboardChipCountJob::class);
        Bus::assertDispatchedAfterResponse(RefreshIncomingEmailDashboardWidgetJob::class);
        Bus::assertDispatchedAfterResponse(RefreshDashboardAuditLogCountJob::class);
    }

    public function test_chip_classification_batches_close_outcomes_for_many_incidents(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        foreach (range(1, 4) as $index) {
            $this->createOpenIncident($admin, $index);
        }

        $queries = $this->capturedQueries(function () use ($admin): void {
            app(DashboardService::class)->dashboardChipCounts(null, $admin);
        });

        $closeOutcomeQueries = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'service_case_close_outcomes'),
        ));

        $this->assertNotSame([], $closeOutcomeQueries);
        $this->assertLessThanOrEqual(2, count($closeOutcomeQueries));
        $this->assertLessThan(4, count($closeOutcomeQueries));

        foreach ($closeOutcomeQueries as $sql) {
            $this->assertStringContainsString('in (', $sql);
            $this->assertGreaterThanOrEqual(4, substr_count($sql, '?'));
        }
    }

    public function test_row_fulfilment_links_are_eager_loaded_once_for_the_page(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $orders = collect(range(1, 3))->map(function (int $index) use ($admin): Order {
            return Order::query()->create([
                'order_id' => 'RD-LINK-'.$index,
                'serial_number' => 'SN-LINK-'.$index,
                'product_name' => 'MFS110',
                'device_model' => 'MFS110',
                'status' => 'active',
                'created_by' => $admin->id,
            ]);
        });

        $primeQueries = $this->capturedQueries(function () use ($orders): void {
            HardwareFulfilmentNavigation::preloadForOrders($orders);
        });

        $resolveQueries = $this->capturedQueries(function () use ($admin, $orders): void {
            foreach ($orders as $order) {
                HardwareFulfilmentNavigation::urlFor($admin, $order);
            }
        });

        $this->assertLessThanOrEqual(2, $this->countMatching($primeQueries, 'hardware_fulfilments'));
        $this->assertGreaterThan(0, $this->countMatching($primeQueries, 'hardware_fulfilments'));
        $this->assertSame(0, $this->countMatching($resolveQueries, 'hardware_fulfilments'));
    }

    /**
     * @param  list<string>  $queries
     */
    private function countMatching(array $queries, string $needle): int
    {
        return collect($queries)->filter(fn (string $sql): bool => str_contains($sql, $needle))->count();
    }

    /**
     * @return list<string>
     */
    private function capturedQueries(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $sql = collect(DB::getQueryLog())
            ->map(fn (array $query): string => strtolower($query['query']))
            ->all();
        DB::disableQueryLog();

        return $sql;
    }

    private function createOpenIncident(User $actor, int $index): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'RD-CHIP-'.$index,
            'serial_number' => 'SN-CHIP-'.$index,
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
            'title' => 'Chip classification '.$index,
            'description' => 'Close outcome batch fixture.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'assigned_to_user_id' => $actor->id,
        ]);
    }
}
