<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentOperationalStage;
use App\Enums\HardwareOperationsSection;
use App\Enums\HardwareWorkspaceFilter;
use App\Models\User;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareWorkspaceUiPolishTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_hardware_shell_renders_eight_kpi_slots_while_strip_is_pending(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->assertSee('data-kpi-live-workspace="action_required"', false)
            ->assertSee('dashboard-kpi-label">Open<', false)
            ->assertSee('dashboard-kpi-label">Overdue<', false)
            ->assertSee('dashboard-kpi-label">Customer Waiting<', false)
            ->assertSee('dashboard-kpi-label">Total Active Cases<', false)
            ->assertSee('dashboard-kpi-label">Refunds<', false)
            ->assertSee('Hardware Orders', false)
            ->assertSee('dashboard-kpi-label">Email Intake<', false)
            ->assertSee('dashboard-kpi-label">To-Do<', false)
            ->assertSee('dashboard-kpi-value--pending', false);
    }

    public function test_hardware_toolbar_leads_with_actions_page_size_and_sr_balance(): void
    {
        config(['pre_shipment_cancellation.enabled' => true]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->assertDontSee('← Desk', false)
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/dashboard-hardware-desk-link/', $html);
        preg_match('/<div class="dashboard-hardware-nav">(.*?)<div class="dashboard-quick-filter/s', $html, $hardwareNav);
        $toolbar = $hardwareNav[1] ?? '';
        $this->assertNotSame('', $toolbar);

        $positions = [
            'actions' => strpos($toolbar, 'data-hardware-actions-toggle'),
            'per_page' => strpos($toolbar, 'data-hardware-per-page-label'),
            'sr' => strpos($toolbar, 'dashboard-shiprocket-balance__brand">SR'),
            'needs_action' => strpos($toolbar, '>Needs Action<'),
            'lifecycle' => strpos($toolbar, 'data-hardware-lifecycle-toggle'),
            'pickup' => strpos($toolbar, 'data-hardware-lifecycle-option="ready_for_pickup"'),
            'shipping' => strpos($toolbar, 'data-hardware-lifecycle-option="shipping"'),
            'completed' => strpos($toolbar, 'data-hardware-lifecycle-option="completed"'),
            'review' => strpos($toolbar, '>Review<'),
            'all' => strpos($toolbar, '>All<'),
        ];
        foreach ($positions as $label => $position) {
            $this->assertNotFalse($position, $label);
        }
        $this->assertLessThan($positions['per_page'], $positions['actions']);
        $this->assertLessThan($positions['sr'], $positions['per_page']);
        $this->assertLessThan($positions['needs_action'], $positions['sr']);
        $this->assertLessThan($positions['lifecycle'], $positions['needs_action']);
        $this->assertLessThan($positions['pickup'], $positions['lifecycle']);
        $this->assertLessThan($positions['shipping'], $positions['pickup']);
        $this->assertLessThan($positions['completed'], $positions['shipping']);
        $this->assertLessThan($positions['review'], $positions['completed']);
        $this->assertLessThan($positions['all'], $positions['review']);
        $this->assertStringContainsString('title="Shiprocket wallet balance"', $toolbar);
        $this->assertStringContainsString('aria-label="Shiprocket wallet balance"', $toolbar);
        $this->assertStringContainsString('title="Ready for Pickup"', $toolbar);
        $this->assertStringContainsString('hw_filter=ready_for_pickup', $toolbar);
        $this->assertStringContainsString('hw_filter=shipping', $toolbar);
        $this->assertStringContainsString('hw_filter=completed', $toolbar);
        $this->assertSame(1, substr_count($toolbar, 'aria-current="page"'));
    }

    public function test_hardware_toolbar_drops_shipping_subpills_and_keeps_actions_after_all(): void
    {
        config(['pre_shipment_cancellation.enabled' => true]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        foreach (['needs_action', 'shipping', 'all', 'review'] as $filter) {
            $html = $this->actingAs($admin)
                ->get(route('dashboard', ['workspace' => 'hardware', 'hw_filter' => $filter]))
                ->assertOk()
                ->getContent();

            $this->assertStringNotContainsString('aria-label="Shipping queues"', $html);
            $this->assertStringNotContainsString('>Out for Pickup<', $html);
            $this->assertStringNotContainsString('>Picked Up<', $html);
            $this->assertStringNotContainsString('dashboard-hardware-selection', $html);
            $this->assertStringContainsString('data-hardware-actions-toggle', $html);
            $this->assertStringContainsString('>Actions<', $html);
            $this->assertStringContainsString('Download package', $html);
            $this->assertStringContainsString('Download labels', $html);
            $this->assertStringContainsString('Download manifests', $html);
            $this->assertStringContainsString('Print manifest (1-page)', $html);
            $this->assertStringContainsString('Open selected', $html);
            $this->assertStringContainsString('Cancel order', $html);
            $this->assertStringContainsString('Clear selection', $html);
            $this->assertStringContainsString('data-hardware-download-package', $html);
            $this->assertStringContainsString('data-hardware-clear-selected', $html);

            preg_match('/<div class="dashboard-hardware-nav">(.*?)<div class="dashboard-quick-filter/s', $html, $hardwareNav);
            $toolbar = $hardwareNav[1] ?? '';
            $actionsPos = strpos($toolbar, 'data-hardware-actions-toggle');
            $allPos = strpos($toolbar, '>All<');
            $searchPos = strpos($html, 'hardware-quick-filter-input');
            $this->assertNotFalse($allPos);
            $this->assertNotFalse($actionsPos);
            $this->assertNotFalse($searchPos);
            $this->assertLessThan($allPos, $actionsPos);
            $this->assertLessThan($searchPos, $actionsPos);
            $this->assertStringNotContainsString('← Desk', $toolbar);
            $this->assertStringContainsString('data-hardware-lifecycle', $toolbar);
        }

        $this->assertTrue(HardwareWorkspaceFilter::Shipping->showsShippingLifecycleSubNav());
        $this->assertTrue(HardwareWorkspaceFilter::OutForPickup->isShipping());
        $this->assertTrue(HardwareWorkspaceFilter::InTransit->isShipping());
        $this->assertTrue(HardwareWorkspaceFilter::PickedUp->isShipping());
        $this->assertSame('out_for_pickup', HardwareWorkspaceFilter::OutForPickup->value);
    }

    public function test_hardware_row_partial_renders_desk_timeline_product_qty_and_status_pill(): void
    {
        $row = new HardwareFulfilmentOperationalRow(
            sourceId: 'RBP1804',
            orderDateIst: '2026-11-06 10:02',
            lastActionDateIst: '2026-11-28 16:54',
            customer: 'Buyer',
            product: 'Mantra L1',
            sku: 'SKU',
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: 'RBP1804ABCDEFGH01',
            invoiceStatus: 'INV',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: 'Allocate Serial',
            nextUrl: null,
            blocker: null,
            fulfilmentId: 42,
            supportOrderId: 7,
            hasFulfilment: true,
            productLines: [
                ['label' => 'Mantra L1 Fingerprint Scanner with very long marketing title', 'qty' => 1],
            ],
            allocatedSerialNumbers: ['RBP1804ABCDEFGH01'],
            expectedSerialQuantity: 1,
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => true,
            'operableFulfilmentIds' => [42 => true],
        ])->render();

        $this->assertStringContainsString('6 Nov, 10:02 → 28 Nov, 16:54', $html);
        $this->assertStringContainsString('dashboard-hardware-status-pill', $html);
        $this->assertStringContainsString('Awaiting Serial', $html);
        $this->assertStringContainsString('dashboard-hardware-product-qty', $html);
        $this->assertStringContainsString('×1', $html);
        $this->assertStringContainsString('dashboard-hardware-action-btn', $html);
        $this->assertStringContainsString('title="', $html);
    }

    public function test_hardware_row_renders_same_day_timeline_once(): void
    {
        $row = new HardwareFulfilmentOperationalRow(
            sourceId: 'RDE318516',
            orderDateIst: '2026-09-08 10:00',
            lastActionDateIst: '2026-09-08 14:30',
            customer: 'Buyer',
            product: 'MFS',
            sku: 'SKU',
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: 'Not allocated',
            invoiceStatus: 'INV',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: 'Allocate Serial',
            nextUrl: null,
            blocker: null,
            fulfilmentId: 15,
            supportOrderId: 1,
            hasFulfilment: true,
            section: HardwareOperationsSection::InProgress,
            productLines: [['label' => 'MFS', 'qty' => 1]],
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => false,
            'operableFulfilmentIds' => [],
        ])->render();

        $this->assertStringContainsString('8 Sep, 10:00 → 14:30', $html);
    }

    public function test_hardware_row_keeps_b2b_superscript_inline_beside_the_name(): void
    {
        $row = new HardwareFulfilmentOperationalRow(
            sourceId: 'RBP1804',
            orderDateIst: '2026-11-06 10:02',
            lastActionDateIst: '2026-11-28 16:54',
            customer: 'Verylongbusinesscustomername',
            product: 'Mantra L1',
            sku: 'SKU',
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: 'Not allocated',
            invoiceStatus: 'INV',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: 'Allocate Serial',
            nextUrl: null,
            blocker: null,
            fulfilmentId: 42,
            supportOrderId: 7,
            hasFulfilment: true,
            isB2bCustomer: true,
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => false,
            'operableFulfilmentIds' => [],
        ])->render();

        $this->assertMatchesRegularExpression(
            '/<span class="dashboard-hardware-customer-line">\s*<span class="dashboard-hardware-customer"[^>]*>Verylongbusinesscustomername<\/span>\s*<sup class="dashboard-hardware-b2b"[^>]*>B<\/sup>/',
            $html,
        );
        $this->assertStringContainsString('title="B2B customer"', $html);
    }

    public function test_hardware_orders_kpi_lifts_the_outer_card_without_an_inner_hover_box(): void
    {
        $loaded = view('dashboard.partials.admin-hardware-stuck-card', [
            'summary' => [
                'today_total' => 4,
                'breakdown' => [
                    ['label' => 'Awaiting Serial', 'count' => 2, 'tone' => 'danger', 'filter' => 'awaiting_serial'],
                ],
            ],
        ])->render();
        $deferred = view('dashboard.partials.admin-hardware-stuck-card-deferred')->render();

        foreach ([$loaded, $deferred] as $html) {
            $this->assertMatchesRegularExpression(
                '/<div class="[^"]*dashboard-u-hover-lift[^"]*admin-hardware-stuck-kpi/',
                $html,
            );
            $this->assertDoesNotMatchRegularExpression(
                '/class="[^"]*admin-hardware-stuck-kpi__nav[^"]*dashboard-u-hover-lift/',
                $html,
            );
        }

        $this->assertStringContainsString('data-hardware-stuck-breakdown-trigger', $loaded);
        $this->assertStringContainsString('admin-hardware-stuck-kpi__breakdown', $loaded);
    }
}
