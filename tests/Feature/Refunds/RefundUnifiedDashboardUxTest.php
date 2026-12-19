<?php

namespace Tests\Feature\Refunds;

use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefundUnifiedDashboardUxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
    }

    public function test_all_chip_in_refund_queue_lists_every_status(): void
    {
        $admin = $this->adminUser();
        $pending = $this->createRefund($admin, 'REF-UX-ALL-PENDING', RefundStatus::Pending);
        $rejected = $this->createRefund($admin, 'REF-UX-ALL-REJECTED', RefundStatus::Rejected);

        $pendingHtml = $this->actingAs($admin)
            ->getJson(route('dashboard.workspace', [
                'workspace' => 'refunds',
                'status' => 'pending',
            ]))
            ->assertOk()
            ->json('panel_html');

        $this->assertStringContainsString('dashboard-case-filter-chip', $pendingHtml);
        $this->assertStringContainsString('>All</span>', $pendingHtml);
        $this->assertStringContainsString($pending->reference_no, $pendingHtml);
        $this->assertStringNotContainsString($rejected->reference_no, $pendingHtml);
        $this->assertStringNotContainsString('View all', $pendingHtml);

        $allHtml = $this->actingAs($admin)
            ->getJson(route('dashboard.workspace', [
                'workspace' => 'refunds',
                'queue' => 'all',
            ]))
            ->assertOk()
            ->json('panel_html');

        $this->assertStringContainsString($pending->reference_no, $allHtml);
        $this->assertStringContainsString($rejected->reference_no, $allHtml);

        $allWithLeftoverStatusHtml = $this->actingAs($admin)
            ->getJson(route('dashboard.workspace', [
                'workspace' => 'refunds',
                'queue' => 'all',
                'status' => 'pending',
            ]))
            ->assertOk()
            ->json('panel_html');

        $this->assertStringContainsString($pending->reference_no, $allWithLeftoverStatusHtml);
        $this->assertStringContainsString($rejected->reference_no, $allWithLeftoverStatusHtml);
        $this->assertMatchesRegularExpression(
            '/dashboard-case-filter-chip[^>]*is-active[^>]*>[\s\S]*?<span class="dashboard-case-filter-chip__label">All<\/span>/',
            $allHtml,
        );
    }

    public function test_refunds_index_renders_unified_dashboard_workspace_ui(): void
    {
        $admin = $this->adminUser();
        $refund = $this->createRefund($admin, 'REF-UX-INDEX-001', RefundStatus::Pending);

        $this->actingAs($admin)
            ->get(route('refunds.index', [
                'status' => 'pending',
                'q' => 'REF-UX-INDEX',
                'order_id' => $refund->order->order_id,
            ]))
            ->assertRedirectToRoute('dashboard', [
                'workspace' => 'refunds',
                'status' => 'pending',
                'q' => 'REF-UX-INDEX',
                'order_id' => $refund->order->order_id,
            ]);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', [
                'workspace' => 'refunds',
                'status' => 'pending',
                'q' => 'REF-UX-INDEX',
                'order_id' => $refund->order->order_id,
            ]))
            ->assertOk()
            ->assertSee('Refund Queue')
            ->assertSee('dashboard-case-filter-chip', false)
            ->assertSee('dashboard-ops-filter', false)
            ->assertSee('Advanced filters')
            ->assertSee('refund-status-pill', false)
            ->assertSee($refund->reference_no)
            ->assertDontSee('Apply Filters')
            ->assertDontSee('Operations refund queue and workflow.')
            ->getContent();

        $this->assertStringNotContainsString('<h2 class="h6 mb-0">Filters</h2>', $html);
        $this->assertStringNotContainsString('text-bg-warning', $html);
    }

    public function test_drawer_partial_returns_refund_details_and_review_controls(): void
    {
        $admin = $this->adminUser();
        $refund = $this->createRefund($admin, 'REF-UX-DRAWER-001', RefundStatus::Pending);

        $this->actingAs($admin)
            ->get(route('refunds.show', ['refund' => $refund, 'drawer' => 1]))
            ->assertOk()
            ->assertSee($refund->reference_no)
            ->assertSee('Overview &amp; Calculation', false)
            ->assertSee('Approve Refund')
            ->assertSee('Reject Refund')
            ->assertSee('refund-status-pill', false)
            ->assertDontSee('Back to Refund Queue');
    }

    public function test_refund_show_page_renders_simplified_unified_view_with_action_forms(): void
    {
        $admin = $this->adminUser();
        $refund = $this->createRefund($admin, 'REF-UX-SHOW-001', RefundStatus::Pending);

        $this->actingAs($admin)
            ->get(route('refunds.show', $refund))
            ->assertOk()
            ->assertSee('Back to Refund Queue')
            ->assertSee($refund->reference_no)
            ->assertSee('Overview &amp; Calculation', false)
            ->assertSee('Approve Refund')
            ->assertSee(route('refunds.approve', $refund), false)
            ->assertSee(route('refunds.reject', $refund), false)
            ->assertSee('Remarks')
            ->assertDontSee('Order &amp; Case Context', false);
    }

    public function test_pending_execution_show_page_keeps_execute_form(): void
    {
        $admin = $this->adminUser();
        $refund = $this->createRefund($admin, 'REF-UX-EXEC-001', RefundStatus::PendingExecution);

        $this->actingAs($admin)
            ->get(route('refunds.show', $refund))
            ->assertOk()
            ->assertSee('Mark Refund Completed')
            ->assertSee(route('refunds.complete', $refund), false);
    }

    private function adminUser(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $admin;
    }

    private function createRefund(User $user, string $referenceNo, RefundStatus $status): RefundRequest
    {
        $order = Order::query()->create([
            'order_id' => 'RD-UX-'.$referenceNo,
            'serial_number' => 'SN-'.$referenceNo,
            'product_name' => 'Radium Device',
            'device_model' => 'Model X',
            'status' => 'active',
            'payment_amount' => 1000,
            'created_by' => $user->id,
        ]);

        return RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => $referenceNo,
            'amount' => 500,
            'refund_amount' => 500,
            'reason' => 'Unified refund UX test request.',
            'status' => $status,
            'requested_by' => $user->id,
        ]);
    }
}
