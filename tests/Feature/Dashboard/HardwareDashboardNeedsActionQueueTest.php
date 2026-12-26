<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentPackageEvidenceKind;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareWorkspaceFilter;
use App\Enums\HardwareWorkspaceScope;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\ChannelSkuMap;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentPackageEvidence;
use App\Models\HardwareFulfilmentSerial;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkQueue;
use App\Services\HardwareFulfilment\HardwareNeedsActionSqlQuery;
use App\Services\HardwareFulfilment\HardwareShipmentEligibility;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HardwareDashboardNeedsActionQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_default_hardware_view_is_needs_action_and_skips_ingested_inspect(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $this->fulfilment('RDE980001', HardwareFulfilmentState::Ingested);
        $this->fulfilment('RDE980002', HardwareFulfilmentState::Ingested);
        $awaiting = $this->fulfilment('RDE980003', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDE980004', HardwareFulfilmentState::InvoiceIssued, serial: true, invoice: true);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware'])))
            ->assertOk()
            ->assertSee('Needs Action')
            ->assertSee('Pickup', false)
            ->assertSee('title="Ready for Pickup"', false)
            ->assertDontSee('Product Mapping Required')
            ->assertDontSee('Awaiting Serial')
            ->assertDontSee('AWB Pending')
            ->assertDontSee('Package Photo Pending')
            ->assertSee('Shipping')
            ->assertSee('Completed')
            ->assertSee('All')
            ->assertDontSee('Out for Delivery')
            ->getContent();

        $this->assertStringContainsString('data-hardware-defer-rows="1"', $html);
        $this->assertStringContainsString('dashboard-hardware-skeleton-row', $html);
        $this->assertStringContainsString('data-hardware-filter="needs_action"', $html);
        $this->assertStringContainsString('data-live-hardware-url="', $html);
        $this->assertStringNotContainsString('RDE980003', $html);
        $this->assertSame(0, $this->inspectedCount($html));

        $rows = $this->hardwareRowsResponse(['queue' => 'hardware']);
        $rowsHtml = (string) $rows->json('rows_html');
        $this->assertStringContainsString('RDE980003', $rowsHtml);
        $this->assertStringContainsString('RDE980004', $rowsHtml);
        $this->assertStringContainsString('Allocate Serial', $rowsHtml);
        $this->assertStringContainsString('Ready for Shipment', $rowsHtml);
        $this->assertSame(2, preg_match_all('/\sdata-hardware-select(\s|>)/', $rowsHtml));
        $this->assertSame(1, (int) $rows->json('filter_counts.awaiting_serial'));
        $this->assertSame(2, (int) $rows->json('inspected_fulfilment_count'));

        $queue = app(HardwareFulfilmentWorkQueue::class);
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $needsAction = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::NeedsAction);
        $this->assertSame(2, $needsAction['unfiltered_total']);
        $this->assertSame(2, $queue->lastInspectedFulfilmentCount);
        $this->assertSame(1, $needsAction['filter_counts']['awaiting_serial']);
        $this->assertSame(2, $needsAction['filter_counts']['needs_action']);

        $all = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::All);
        $this->assertSame(4, $all['unfiltered_total']);
        $this->assertSame(4, $queue->lastInspectedFulfilmentCount);

        $allRows = (string) $this->hardwareRowsResponse(['hw_filter' => 'all'])->json('rows_html');
        $this->assertStringContainsString('RDE980001', $allRows);
        $this->assertStringContainsString('RDE980003', $allRows);
        $this->assertStringContainsString('RDE980004', $allRows);

        $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware', 'hw_scope' => 'shipped'])))
            ->assertOk()
            ->assertSee('Completed')
            ->assertSee('Delivered');

        $shippingShell = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware', 'hw_filter' => 'shipping'])))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('aria-label="Shipping queues"', $shippingShell);
        $this->assertStringNotContainsString('>Out for Pickup<', $shippingShell);
        $this->assertStringNotContainsString('>In Transit<', $shippingShell);
        $this->assertStringNotContainsString('>Picked Up<', $shippingShell);
        $this->assertStringContainsString('data-hardware-actions-toggle', $shippingShell);
        $this->assertStringContainsString('title="Ready for Pickup"', $shippingShell);
        $this->assertStringNotContainsString('Out for Delivery', $shippingShell);
        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'out_for_pickup']))
            ->assertOk();
        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'in_transit']))
            ->assertOk();
        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'picked_up']))
            ->assertOk();

        $this->actingAs($admin)
            ->getJson(route('dashboard.live.hardware', [
                'ids' => [$awaiting->id],
                'hw_filter' => 'needs_action',
            ]))
            ->assertOk()
            ->assertJsonPath('rows.0.fulfilment_id', $awaiting->id)
            ->assertJsonPath('rows.0.filter', 'awaiting_serial');

        $this->assertSame(HardwareFulfilmentState::ReadyForFulfilment, $awaiting->fresh()->state);
    }

    public function test_ready_for_pickup_is_top_level_peer_to_needs_action(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $ready = $this->fulfilment(
            'RDE990001',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB990001',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            ready: true,
        );
        $this->fulfilment('RDE990002', HardwareFulfilmentState::ReadyForFulfilment);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware', 'hw_filter' => 'ready_for_pickup'])))
            ->assertOk()
            ->getContent();
        $readyRows = (string) $this->hardwareRowsResponse(['hw_filter' => 'ready_for_pickup'])->json('rows_html');
        $this->assertStringContainsString('RDE990001', $readyRows);
        $this->assertStringNotContainsString('RDE990002', $readyRows);

        $this->assertStringContainsString('data-hardware-filter="ready_for_pickup"', $html);
        $this->assertSame(1, (int) $this->hardwareRowsResponse(['hw_filter' => 'ready_for_pickup'])->json('filter_counts.ready_for_pickup'));
        preg_match('/<div class="dashboard-hardware-nav">(.*?)<div class="dashboard-quick-filter/s', $html, $hardwareNav);
        $this->assertSame(1, substr_count($hardwareNav[1] ?? '', 'aria-current="page"'));

        $needsActionHtml = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware', 'hw_filter' => 'needs_action'])))
            ->assertOk()
            ->getContent();
        $needsRows = (string) $this->hardwareRowsResponse(['hw_filter' => 'needs_action'])->json('rows_html');
        $this->assertStringContainsString('RDE990002', $needsRows);
        $this->assertStringNotContainsString('RDE990001', $needsRows);

        $this->assertStringContainsString('data-hardware-filter="needs_action"', $needsActionHtml);
        $this->assertDoesNotMatchRegularExpression(
            '/id="dashboard-hardware-workspace"[^>]*data-hardware-filter="ready_for_pickup"/',
            $needsActionHtml,
        );

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $sql = app(HardwareNeedsActionSqlQuery::class);
        $this->assertSame(1, $sql->filterCounts($from, $to)['ready_for_pickup']);
        $this->assertSame(
            1,
            app(HardwareFulfilmentWorkQueue::class)->dashboard(
                $from,
                $to,
                '',
                HardwareWorkspaceScope::Active,
                HardwareWorkspaceFilter::ReadyForPickup,
            )['unfiltered_total'],
        );
        $this->assertSame((int) $ready->id, (int) app(HardwareFulfilmentWorkQueue::class)->dashboard(
            $from,
            $to,
            '',
            HardwareWorkspaceScope::Active,
            HardwareWorkspaceFilter::ReadyForPickup,
        )['rows']->first()?->fulfilmentId);
    }

    public function test_cancelled_historical_duplicate_is_excluded_from_ready_for_pickup_workspace(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $this->actingAs($admin);

        $this->fulfilment(
            'RDE990003',
            HardwareFulfilmentState::CancelledHistoricalDuplicate,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB990003',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            ready: true,
        );

        $readyPickupRows = (string) $this->hardwareRowsResponse(['hw_filter' => 'ready_for_pickup'])->json('rows_html');
        $this->assertStringNotContainsString('RDE990003', $readyPickupRows);

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $this->assertSame(
            0,
            app(HardwareNeedsActionSqlQuery::class)->filterCounts($from, $to)['ready_for_pickup'],
        );
    }

    public function test_ready_for_pickup_workspace_selection_is_presentation_only(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $this->fulfilment(
            'RDE990004',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB990004',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            ready: true,
        );

        $html = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware', 'hw_filter' => 'ready_for_pickup'])))
            ->assertOk()
            ->assertSee('Open selected')
            ->assertDontSee('Bulk Generate')
            ->assertDontSee('hardware-fulfilments/bulk/labels', false)
            ->assertDontSee('hardware-fulfilments/bulk/manifest', false)
            ->getContent();

        $rowsHtml = (string) $this->hardwareRowsResponse(['hw_filter' => 'ready_for_pickup'])->json('rows_html');
        $this->assertStringContainsString('data-hardware-select', $rowsHtml);
        $this->assertStringNotContainsString('data-batch-assign', $html);
        $this->assertStringNotContainsString('data-batch-assign', $rowsHtml);
    }

    public function test_needs_action_paginates_without_rendering_the_full_queue(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        for ($i = 1; $i <= 45; $i++) {
            $this->fulfilment(sprintf('RDE981%03d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $this->actingAs($admin);

        $first = (string) $this->hardwareRowsResponse(['queue' => 'hardware'])->json('rows_html');
        $firstPagination = (string) $this->hardwareRowsResponse(['queue' => 'hardware'])->json('pagination_html');
        $this->assertStringContainsString('Showing 1–25 of 45', $firstPagination);
        $this->assertStringContainsString('Page 1 of 2', $firstPagination);
        $this->assertStringNotContainsString('data-hardware-load-more', $firstPagination);
        $this->assertSame(25, preg_match_all('/\sdata-hardware-select(\s|>)/', $first));
        $this->assertSame(25, (int) $this->hardwareRowsResponse(['queue' => 'hardware'])->json('inspected_fulfilment_count'));

        $second = (string) $this->hardwareRowsResponse(['queue' => 'hardware', 'hw_page' => 2])->json('rows_html');
        $this->assertSame(20, preg_match_all('/\sdata-hardware-select(\s|>)/', $second));
        $this->assertSame(20, (int) $this->hardwareRowsResponse(['queue' => 'hardware', 'hw_page' => 2])->json('inspected_fulfilment_count'));
    }

    public function test_sql_counts_match_three_needs_action_queues_and_exclude_ingested_and_shipped(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $this->fulfilment('RDE982001', HardwareFulfilmentState::Ingested);
        $this->fulfilment('RDE982002', HardwareFulfilmentState::ReadyForFulfilment, mapped: false);
        $awaiting = $this->fulfilment('RDE982003', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDE982004', HardwareFulfilmentState::ShipmentCreated, serial: true, invoice: true, bound: true);
        $this->fulfilment(
            'RDE982005',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB982005',
            label: true,
            pickup: true,
            manifest: true,
        );
        $this->fulfilment(
            'RDE982006',
            HardwareFulfilmentState::Shipped,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB982006',
            label: true,
            pickup: true,
            manifest: true,
        );

        $queue = app(HardwareFulfilmentWorkQueue::class);
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $dashboard = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::NeedsAction);

        $this->assertSame(1, $dashboard['filter_counts']['mapping_required']);
        $this->assertSame(1, $dashboard['filter_counts']['awaiting_serial']);
        $this->assertSame(1, $dashboard['filter_counts']['awb_pending']);
        $this->assertArrayNotHasKey('package_photo_pending', $dashboard['filter_counts']);
        $this->assertSame(3, $dashboard['filter_counts']['needs_action']);
        $this->assertSame(3, $dashboard['unfiltered_total']);
        $this->assertSame(3, $dashboard['rows']->count());
        $this->assertSame(3, $queue->lastInspectedFulfilmentCount);
        $this->assertSame(1, $dashboard['filter_counts']['completed']);

        $mapping = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::MappingRequired);
        $this->assertSame(['RDE982002'], $mapping['rows']->pluck('sourceId')->all());
        $this->assertSame(1, $queue->lastInspectedFulfilmentCount);

        $serial = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::AwaitingSerial);
        $this->assertSame(['RDE982003'], $serial['rows']->pluck('sourceId')->all());

        $awb = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::AwbPending);
        $this->assertSame(['RDE982004'], $awb['rows']->pluck('sourceId')->all());

        $shipping = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::Shipping);
        $this->assertContains('RDE982005', $shipping['rows']->pluck('sourceId')->all());

        $search = $queue->dashboard($from, $to, 'RDE982003', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::NeedsAction);
        $this->assertSame(1, $search['filter_counts']['awaiting_serial']);
        $this->assertSame(0, $search['filter_counts']['mapping_required']);
        $this->assertSame(0, $search['filter_counts']['awb_pending']);
        $this->assertArrayNotHasKey('package_photo_pending', $search['filter_counts']);
        $this->assertSame(['RDE982003'], $search['rows']->pluck('sourceId')->all());

        $this->actingAs($admin);

        $mappingRows = (string) $this->hardwareRowsResponse(['hw_filter' => 'mapping_required'])->json('rows_html');
        $this->assertStringContainsString('RDE982002', $mappingRows);
        $this->assertStringNotContainsString('RDE982003', $mappingRows);
        $this->assertStringNotContainsString('RDE982001', $mappingRows);

        $this->assertSame(HardwareFulfilmentState::ReadyForFulfilment, $awaiting->fresh()->state);
    }

    public function test_sql_counts_do_not_inspect_or_load_all_fulfilments(): void
    {
        $this->seedCatalog();
        $this->fulfilment('RDE983001', HardwareFulfilmentState::Ingested);
        $this->fulfilment('RDE983002', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDE983003', HardwareFulfilmentState::ShipmentCreated, serial: true, invoice: true, bound: true);
        $this->fulfilment('RDE983004', HardwareFulfilmentState::Shipped, serial: true, invoice: true, bound: true, awb: 'AWB983004');

        $this->mock(HardwareShipmentEligibility::class, function ($mock): void {
            $mock->shouldNotReceive('inspect');
        });

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $counts = app(HardwareNeedsActionSqlQuery::class)->filterCounts($from, $to, '');

        $this->assertSame(0, $counts['mapping_required']);
        $this->assertSame(1, $counts['awaiting_serial']);
        $this->assertSame(1, $counts['awb_pending']);
        $this->assertArrayNotHasKey('package_photo_pending', $counts);
        $this->assertSame(2, $counts['needs_action']);
        $this->assertSame(1, $counts['completed']);
    }

    public function test_date_and_search_filters_apply_to_sql_counts_and_selected_queue_is_bounded(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $this->fulfilment('RDE984001', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDE984002', HardwareFulfilmentState::ReadyForFulfilment, mapped: false);
        $rin = Order::query()->create([
            'order_id' => 'RIN984003',
            'product_name' => 'MFS 110',
            'status' => 'active',
            'customer_name' => 'RIN buyer',
            'created_by' => User::factory()->create(['is_active' => true])->id,
        ]);
        $rin->forceFill(['created_at' => '2026-09-07 10:00:00'])->save();
        $oldRin = Order::query()->create([
            'order_id' => 'RIN984004',
            'product_name' => 'MFS 110',
            'status' => 'active',
            'customer_name' => 'Old RIN',
            'created_by' => User::factory()->create(['is_active' => true])->id,
        ]);
        $oldRin->forceFill(['created_at' => '2026-08-01 10:00:00'])->save();

        $from = Carbon::parse('2026-09-06 00:00:00', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE)->startOfDay();
        $to = Carbon::parse('2026-09-08 00:00:00', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE)->endOfDay();
        $queue = app(HardwareFulfilmentWorkQueue::class);

        $counts = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::NeedsAction);
        $this->assertSame(1, $counts['filter_counts']['awaiting_serial']);
        $this->assertSame(2, $counts['filter_counts']['mapping_required']);
        $this->assertSame(3, $counts['filter_counts']['needs_action']);
        $this->assertSame(3, $counts['unfiltered_total']);
        $this->assertSame(2, $queue->lastInspectedFulfilmentCount);

        $search = $queue->dashboard($from, $to, 'RDE984001', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::NeedsAction);
        $this->assertSame(1, $search['filter_counts']['awaiting_serial']);
        $this->assertSame(0, $search['filter_counts']['mapping_required']);
        $this->assertSame(['RDE984001'], $search['rows']->pluck('sourceId')->all());

        $mapping = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::MappingRequired);
        $this->assertSame(2, $mapping['unfiltered_total']);
        $this->assertNotContains('RDE984001', $mapping['rows']->pluck('sourceId')->all());
        $this->assertContains('RDE984002', $mapping['rows']->pluck('sourceId')->all());
        $this->assertContains('RIN984003', $mapping['rows']->pluck('sourceId')->all());
        $this->assertNotContains('RIN984004', $mapping['rows']->pluck('sourceId')->all());

        $this->actingAs($admin);

        $rows = (string) $this->hardwareRowsResponse([
            'hw_filter' => 'awaiting_serial',
            'from' => '2026-09-06',
            'to' => '2026-09-08',
        ])->json('rows_html');
        $this->assertStringContainsString('RDE984001', $rows);
        $this->assertStringNotContainsString('RDE984002', $rows);
        $this->assertStringNotContainsString('RIN984003', $rows);
    }

    public function test_legacy_exceptions_queue_still_filters_rows(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();
        $this->fulfilment('RDE985001', HardwareFulfilmentState::ReadyForFulfilment, mapped: false);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware', 'hw_queue' => 'exceptions'])))
            ->assertOk()
            ->getContent();
        $exceptionRows = (string) $this->hardwareRowsResponse(['hw_queue' => 'exceptions'])->json('rows_html');
        $this->assertStringContainsString('RDE985001', $exceptionRows);
        $this->assertStringContainsString('data-hardware-filter="exceptions"', $html);
        $this->assertSame(1, preg_match_all('/\sdata-hardware-select(\s|>)/', $exceptionRows));
    }

    public function test_shipping_subfilters_use_provider_track_sql_without_inspecting_delivered(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $this->actingAs($admin);

        $this->fulfilment(
            'RDE987001',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB987001',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'out_for_pickup',
        );
        $this->fulfilment(
            'RDE987002',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB987002',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'delivered',
        );
        $this->fulfilment(
            'RDE987003',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB987003',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'in_transit',
        );

        $response = $this->hardwareRowsResponse(['hw_filter' => 'out_for_pickup']);
        $rowsHtml = (string) $response->json('rows_html');
        $this->assertStringContainsString('RDE987001', $rowsHtml);
        $this->assertStringNotContainsString('RDE987002', $rowsHtml);
        $this->assertStringNotContainsString('RDE987003', $rowsHtml);
        $this->assertStringNotContainsString('Out for Delivery', $rowsHtml);
        $this->assertSame(1, (int) $response->json('filter_counts.out_for_pickup'));
        $this->assertSame(1, (int) $response->json('filter_counts.in_transit'));
        $this->assertSame(1, preg_match_all('/\sdata-hardware-select(\s|>)/', $rowsHtml));
        $this->assertSame(1, (int) $response->json('inspected_fulfilment_count'));

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $counts = app(HardwareNeedsActionSqlQuery::class)->filterCounts($from, $to);
        $this->assertSame(1, $counts['out_for_pickup']);
        $this->assertSame(1, $counts['in_transit']);
        $this->assertSame(0, $counts['picked_up']);
        $this->assertSame(2, $counts['shipping']);
    }

    public function test_pre_cutoff_ingested_rows_are_excluded_from_all_and_scheduled_queues(): void
    {
        $this->seedCatalog();

        $legacy = $this->fulfilment(
            'RDE317886',
            HardwareFulfilmentState::Ingested,
            orderedAt: '2026-09-03 17:43:11',
            ingestedAt: '2026-09-14 23:35:02',
        );
        $postIngested = $this->fulfilment(
            'RDE985001',
            HardwareFulfilmentState::Ingested,
            orderedAt: '2026-09-06 10:00:00',
            ingestedAt: '2026-09-06 12:00:00',
        );
        $active = $this->fulfilment(
            'RDE985002',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB985002',
            orderedAt: '2026-09-06 11:00:00',
        );

        $sql = app(HardwareNeedsActionSqlQuery::class);
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);

        $allPage = $sql->allActivePage($from, $to, '', 1, 50);
        $this->assertNotContains($legacy->id, $allPage['fulfilment_ids']);
        $this->assertContains($postIngested->id, $allPage['fulfilment_ids']);
        $this->assertContains($active->id, $allPage['fulfilment_ids']);
        $this->assertSame(2, $allPage['total']);

        $scheduled = $sql->scheduledPage($from, $to, '', 1, 50);
        $this->assertNotContains($legacy->id, $scheduled['fulfilment_ids']);
        $this->assertContains($postIngested->id, $scheduled['fulfilment_ids']);

        $queue = app(HardwareFulfilmentWorkQueue::class);
        $this->assertSame(2, $queue->workspaceTotal($from, $to));

        $allDash = $queue->dashboard($from, $to, '', HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::All);
        $this->assertSame(2, $allDash['unfiltered_total']);

        $this->assertDatabaseHas('hardware_fulfilments', ['source_id' => 'RDE317886', 'state' => HardwareFulfilmentState::Ingested->value]);
    }

    public function test_default_hardware_shell_does_not_materialize_ingested_majority(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        for ($i = 1; $i <= 72; $i++) {
            $this->fulfilment(sprintf('RDE986%03d', $i), HardwareFulfilmentState::Ingested);
        }
        $this->fulfilment('RDE986073', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDE986074', HardwareFulfilmentState::ReadyForFulfilment, mapped: false);
        $this->fulfilment('RDE986075', HardwareFulfilmentState::ShipmentCreated, serial: true, invoice: true, bound: true);
        $this->fulfilment(
            'RDE986076',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB986076',
            label: true,
            pickup: true,
            manifest: true,
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $shellStarted = hrtime(true);
        $shell = $this->actingAs($admin)
            ->get(route('dashboard', $this->dashboardQuery(['queue' => 'hardware'])))
            ->assertOk()
            ->getContent();
        $shellMs = (hrtime(true) - $shellStarted) / 1e6;
        $shellLog = DB::getQueryLog();
        DB::flushQueryLog();

        $rowsStarted = hrtime(true);
        $rows = $this->hardwareRowsResponse(['queue' => 'hardware']);
        $rowsHtml = (string) $rows->json('rows_html');
        $rowsMs = (hrtime(true) - $rowsStarted) / 1e6;
        $rowsLog = DB::getQueryLog();
        DB::flushQueryLog();
        DB::disableQueryLog();

        $this->assertStringContainsString('data-hardware-defer-rows="1"', $shell);
        $this->assertStringNotContainsString('RDE986073', $shell);
        $this->assertSame(0, $this->inspectedCount($shell));
        $this->assertLessThan(120_000, strlen($shell));

        $this->assertStringContainsString('RDE986073', $rowsHtml);
        $this->assertStringContainsString('RDE986074', $rowsHtml);
        $this->assertStringContainsString('RDE986075', $rowsHtml);
        $this->assertStringNotContainsString('RDE986076', $rowsHtml);
        $this->assertStringNotContainsString('RDE986001', $rowsHtml);
        $this->assertSame(3, preg_match_all('/\sdata-hardware-select(\s|>)/', $rowsHtml));
        $this->assertSame(3, (int) $rows->json('inspected_fulfilment_count'));
        $this->assertSame(1, (int) $rows->json('filter_counts.mapping_required'));
        $this->assertSame(1, (int) $rows->json('filter_counts.awaiting_serial'));
        $this->assertSame(1, (int) $rows->json('filter_counts.awb_pending'));
        $this->assertArrayNotHasKey('package_photo_pending', (array) $rows->json('filter_counts'));
        $this->assertLessThan(80, count($shellLog));
        $this->assertLessThan(2500, $shellMs);
        $this->assertLessThan(2500, $rowsMs);
    }

    public function test_status_pill_follows_the_latest_courier_scan(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();
        $this->actingAs($admin);

        $this->fulfilment(
            'RDE46TR001',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB46TR001',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'in_transit',
            ready: true,
        );
        $this->fulfilment(
            'RDE46TR002',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB46TR002',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'out_for_delivery',
            ready: true,
        );
        $this->fulfilment(
            'RDE46TR003',
            HardwareFulfilmentState::Shipped,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB46TR003',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'delivered',
        );
        $stale = $this->fulfilment(
            'RDE46TR004',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB46TR004',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            ready: true,
        );
        Shipment::query()->where('hardware_fulfilment_id', $stale->id)->update([
            'provider_track_normalized' => 'pickup_queued',
            'provider_track_status' => 'Pickup Queued',
            'last_scan_activity' => 'Out for Delivery',
        ]);
        $this->fulfilment(
            'RDE46TR005',
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB46TR005',
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: 'ndr',
            ready: true,
        );

        $shipping = (string) $this->hardwareRowsResponse(['hw_filter' => 'shipping'])->json('rows_html');
        $this->assertStringContainsString('RDE46TR001', $shipping);
        $this->assertStringContainsString('dashboard-hardware-status-pill--transit', $shipping);
        $this->assertStringContainsString('>In Transit<', $shipping);
        $this->assertStringContainsString('RDE46TR002', $shipping);
        $this->assertStringContainsString('dashboard-hardware-status-pill--delivery', $shipping);
        $this->assertStringContainsString('>Out for Delivery<', $shipping);
        $this->assertStringContainsString('RDE46TR004', $shipping);
        $this->assertStringContainsString('RDE46TR005', $shipping);
        $this->assertStringContainsString('dashboard-hardware-status-pill--ndr', $shipping);
        $this->assertStringContainsString('>NDR / Failed<', $shipping);

        $inTransit = (string) $this->hardwareRowsResponse(['hw_filter' => 'in_transit'])->json('rows_html');
        $this->assertStringContainsString('RDE46TR001', $inTransit);
        $this->assertStringContainsString('RDE46TR002', $inTransit);
        $this->assertStringContainsString('RDE46TR004', $inTransit);
        $this->assertStringContainsString('RDE46TR005', $inTransit);

        $ready = (string) $this->hardwareRowsResponse(['hw_filter' => 'ready_for_pickup'])->json('rows_html');
        $this->assertStringNotContainsString('RDE46TR001', $ready);
        $this->assertStringNotContainsString('RDE46TR002', $ready);
        $this->assertStringNotContainsString('RDE46TR004', $ready);
        $this->assertStringNotContainsString('RDE46TR005', $ready);

        $all = (string) $this->hardwareRowsResponse(['hw_filter' => 'all'])->json('rows_html');
        $this->assertStringContainsString('>In Transit<', $all);
        $this->assertStringContainsString('>Out for Delivery<', $all);
        $this->assertStringContainsString('>NDR / Failed<', $all);

        $deliveredRows = (string) $this->hardwareRowsResponse(['hw_filter' => 'delivered'])->json('rows_html');
        $this->assertStringContainsString('RDE46TR003', $deliveredRows);
        $this->assertStringContainsString('dashboard-hardware-status-pill--delivered', $deliveredRows);
        $this->assertStringContainsString('>Delivered<', $deliveredRows);
        $this->assertStringNotContainsString('>Ready for Pickup<', $deliveredRows);
        $this->assertStringNotContainsString('>Ready for Pickup<', $shipping);
        $this->assertStringNotContainsString('>Ready for Pickup<', $all);
        $this->assertStringNotContainsString('>Ready for Pickup<', $inTransit);
    }

    public function test_status_pill_precedence_keeps_in_transit_clean_and_surfaces_exceptions(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();
        $this->actingAs($admin);
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'Asia/Kolkata'));

        try {
            $moving = $this->trackedFulfilment('RDE46EX001', 'in_transit', 'In Transit at Mumbai Hub', '2026-12-10');
            $this->trackedFulfilment('RDE46EX002', 'in_transit', 'In Transit at Delhi Hub', '2026-12-08');
            $this->trackedFulfilment('RDE46EX003', 'in_transit', 'In Transit at Jaipur Hub', '2026-12-07');
            $this->trackedFulfilment('RDE46EX004', 'in_transit', 'RTO Initiated', '2026-12-09');
            $this->trackedFulfilment('RDE46EX005', 'delivered', 'RTO Delivered', '2026-12-01');
            $this->trackedFulfilment('RDE46EX006', 'in_transit', 'Failed delivery attempt', '2026-12-01');
            $this->trackedFulfilment('RDE46EX007', 'out_for_delivery', 'Out for Delivery', '2026-12-01');
            $this->trackedFulfilment('RDE46EX008', 'delivered', 'Delivered', '2026-12-01');

            $movingHtml = $this->pillHtml('RDE46EX001');
            $this->assertStringContainsString('>In Transit<', $movingHtml);
            $this->assertStringContainsString('dashboard-hardware-status-pill--transit', $movingHtml);
            $this->assertStringNotContainsString('Mumbai', $movingHtml);
            $this->assertSame('in_transit', $moving->shipment?->provider_track_normalized);

            $todayHtml = $this->pillHtml('RDE46EX002');
            $this->assertStringContainsString('>In Transit<', $todayHtml);
            $this->assertStringNotContainsString('>Delayed<', $todayHtml);
            $this->assertStringNotContainsString('Delhi', $todayHtml);

            $delayedHtml = $this->pillHtml('RDE46EX003');
            $this->assertStringContainsString('>Delayed<', $delayedHtml);
            $this->assertStringContainsString('dashboard-hardware-status-pill--delayed', $delayedHtml);
            $this->assertStringNotContainsString('Jaipur', $delayedHtml);

            $rtoHtml = $this->pillHtml('RDE46EX004');
            $this->assertStringContainsString('>RTO<', $rtoHtml);
            $this->assertStringContainsString('dashboard-hardware-status-pill--rto', $rtoHtml);

            $rtoDeliveredHtml = $this->pillHtml('RDE46EX005');
            $this->assertStringContainsString('>RTO<', $rtoDeliveredHtml);
            $this->assertStringNotContainsString('>Delivered<', $rtoDeliveredHtml);

            $ndrHtml = $this->pillHtml('RDE46EX006');
            $this->assertStringContainsString('>NDR / Failed<', $ndrHtml);
            $this->assertStringContainsString('dashboard-hardware-status-pill--ndr', $ndrHtml);

            $ofdHtml = $this->pillHtml('RDE46EX007');
            $this->assertStringContainsString('>Out for Delivery<', $ofdHtml);
            $this->assertStringContainsString('dashboard-hardware-status-pill--delivery', $ofdHtml);
            $this->assertStringNotContainsString('>Delayed<', $ofdHtml);

            $deliveredHtml = $this->pillHtml('RDE46EX008');
            $this->assertStringContainsString('>Delivered<', $deliveredHtml);
            $this->assertStringContainsString('dashboard-hardware-status-pill--delivered', $deliveredHtml);
            $this->assertStringNotContainsString('>Delayed<', $deliveredHtml);
            $this->assertStringNotContainsString('>RTO<', $deliveredHtml);

            $inTransit = (string) $this->hardwareRowsResponse(['hw_filter' => 'in_transit', 'q' => 'RDE46EX003'])->json('rows_html');
            $this->assertStringContainsString('RDE46EX003', $inTransit);
            $this->assertStringContainsString('>Delayed<', $inTransit);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * @return TestResponse
     */
    protected function hardwareRowsResponse(array $params = [])
    {
        return $this->getJson(route('dashboard.hardware.rows', $params));
    }

    private function inspectedCount(string $html): int
    {
        return (int) (preg_match('/data-hardware-inspected-count="(\d+)"/', $html, $match) ? $match[1] : -1);
    }

    protected function seedCatalog(): void
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'RBMFS110L1',
            'name' => 'MFS110',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 2549,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        ChannelSkuMap::query()->create([
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'model_id' => 946,
            'inventory_product_id' => $product->id,
            'catalog_sku' => 'RBMFS110L1',
            'channel_sku' => '946',
        ]);
    }

    protected function fulfilment(
        string $sourceId,
        HardwareFulfilmentState $state,
        bool $serial = false,
        bool $invoice = false,
        bool $mapped = true,
        bool $bound = false,
        ?string $awb = null,
        bool $label = false,
        bool $pickup = false,
        bool $manifest = false,
        bool $evidence = false,
        ?string $track = null,
        bool $ready = false,
        ?string $orderedAt = '2026-09-07 04:30:00',
        ?string $ingestedAt = null,
    ): HardwareFulfilment {
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'MFS 110',
            'status' => 'active',
            'customer_name' => 'Buyer '.$sourceId,
            'cashfree_payment_id' => 'cf_'.$sourceId,
            'created_by' => $creator->id,
        ]);
        $order->forceFill(['created_at' => '2026-09-07 10:00:00'])->save();

        $invoiceModel = null;
        if ($invoice) {
            $invoiceModel = StatutoryInvoice::query()->create([
                'invoice_number' => 'INV-'.$sourceId,
                'document_type' => 'tax_invoice',
                'status' => 'issued',
                'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
                'source_type' => 'commerce_order',
                'source_id' => $sourceId,
                'idempotency_key' => 'invoice:'.$sourceId,
                'invoice_value' => 2549,
                'issued_at' => now(),
            ]);
        }

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => 'Buyer '.$sourceId,
            'received_at' => now(),
            'ordered_at' => $orderedAt,
            'support_order_id' => $order->id,
            'statutory_invoice_id' => $invoiceModel?->id,
        ]);
        $commerceItem = CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => 'RBMFS110L1',
            'catalog_sku' => 'MFS110',
            'model_id' => $mapped ? 946 : 99999,
            'shipping_line_kind' => HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND,
            'requires_shipping' => true,
            'description' => 'MFS110',
            'qty' => 1,
            'unit_price' => 2549,
            'gst_percentage' => 18,
            'taxable_value' => 2160.17,
            'tax_total' => 388.83,
            'line_total' => 2549,
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => $state,
            'support_order_id' => $order->id,
            'statutory_invoice_id' => $invoiceModel?->id,
            'ingested_at' => $ingestedAt ?? now(),
        ]);

        if ($serial) {
            HardwareFulfilmentSerial::query()->create([
                'hardware_fulfilment_id' => $fulfilment->id,
                'commerce_order_item_id' => $commerceItem->id,
                'line_no' => 1,
                'position' => 1,
                'serial_number' => 'SN-'.$sourceId,
                'status' => HardwareFulfilmentSerialStatus::Allocated,
                'allocated_at' => now(),
            ]);
        }

        if ($bound || $awb !== null || $label || $pickup || $manifest) {
            $shipment = Shipment::query()->create([
                'shipment_no' => 'HW-'.$sourceId,
                'commerce_order_id' => $commerce->id,
                'hardware_fulfilment_id' => $fulfilment->id,
                'provider' => 'shiprocket',
                'status' => $awb !== null ? ShipmentStatus::AwbAssigned : ShipmentStatus::Created,
                'external_order_id' => $bound ? 'ext-'.$sourceId : null,
                'external_shipment_id' => $bound ? 'shp-'.$sourceId : null,
                'awb' => $awb,
                'label_url' => $label ? '/labels/'.$sourceId.'.pdf' : null,
                'pickup_requested_at' => $pickup ? now() : null,
                'manifest_id' => $manifest ? 'man-'.$sourceId : null,
                'provider_track_normalized' => $track,
                'provider_track_status' => $track,
                'idempotency_key' => 'ship:'.$sourceId,
                'correlation_id' => (string) Str::uuid(),
            ]);
            $fulfilment->forceFill([
                'shipment_id' => $shipment->id,
                'awb' => $awb,
            ])->save();
        }

        if ($evidence) {
            HardwareFulfilmentPackageEvidence::query()->create([
                'hardware_fulfilment_id' => $fulfilment->id,
                'kind' => HardwareFulfilmentPackageEvidenceKind::PackageLabelApplied,
                'disk' => 'local',
                'path' => 'evidence/'.$sourceId.'.jpg',
                'original_filename' => $sourceId.'.jpg',
                'mime_type' => 'image/jpeg',
                'size_bytes' => 12,
                'uploaded_by_user_id' => $creator->id,
                'uploaded_at' => now(),
            ]);
        }

        if ($ready) {
            $readyUpdates = ['ready_for_pickup_at' => now()];
            if ($state !== HardwareFulfilmentState::CancelledHistoricalDuplicate) {
                $readyUpdates['state'] = HardwareFulfilmentState::AwbAssigned;
            }
            $fulfilment->forceFill($readyUpdates)->save();
        }

        return $fulfilment->fresh() ?? $fulfilment;
    }

    private function trackedFulfilment(string $sourceId, string $track, string $scan, string $edd): HardwareFulfilment
    {
        $fulfilment = $this->fulfilment(
            $sourceId,
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: 'AWB'.$sourceId,
            label: true,
            pickup: true,
            manifest: true,
            evidence: true,
            track: $track,
            ready: true,
        );
        Shipment::query()->where('hardware_fulfilment_id', $fulfilment->id)->update([
            'provider_track_normalized' => $track,
            'provider_track_status' => $track,
            'last_scan_activity' => $scan,
            'provider_edd_at' => $edd.' 00:00:00',
        ]);

        return $fulfilment->fresh(['shipment']) ?? $fulfilment;
    }

    private function pillHtml(string $sourceId): string
    {
        return (string) $this->hardwareRowsResponse([
            'hw_filter' => 'all',
            'q' => $sourceId,
        ])->json('rows_html');
    }
}
