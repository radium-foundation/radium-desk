<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\IncomingEmail\IncomingEmailWorkspaceReadState;
use App\Support\Customer360\Customer360AgentLanguagePresenter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360CompactHeaderActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_hardware_drawer_uses_compact_actions_without_tile_row(): void
    {
        [$agent, $incident] = $this->hardwareIncident(IncidentStatus::Open);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-quick-toolbar-btn--actions', $html);
        $this->assertStringContainsString('c360-quick-toolbar-btn--inline', $html);
        $this->assertStringContainsString('c360-quick-toolbar--inline', $html);
        $this->assertStringContainsString('>Actions<', $html);
        $this->assertStringContainsString('>Contact<', $html);
        $this->assertStringContainsString('>Customer<', $html);
        $this->assertStringContainsString('>Case<', $html);
        $this->assertStringContainsString('>Order &amp; Appointments<', $html);
        $this->assertStringContainsString('data-c360-shortcut-action="email"', $html);
        $this->assertStringContainsString('data-c360-shortcut-action="whatsapp"', $html);
        $this->assertStringContainsString('data-c360-shortcut-action="call"', $html);
        $this->assertStringNotContainsString('title="Call customer (C)"', $html);
        $this->assertMatchesRegularExpression(
            '/data-customer-360-section="operations-header"[\\s\\S]*c360-quick-toolbar-btn--inline[\\s\\S]*<\\/header>/',
            $html,
        );
        $this->assertSame(0, preg_match('/<\\/header>\\s*<nav[^>]*data-c360-quick-toolbar/', $html));
        $this->assertStringNotContainsString('Open Fulfilment', $html);
    }

    public function test_actions_unread_badge_renders_only_for_a_positive_count(): void
    {
        [$agent, $incident] = $this->hardwareIncident(IncidentStatus::Open);

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(2);
        });

        $withUnread = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-quick-toolbar-actions-badge', $withUnread);
        $this->assertStringContainsString('aria-label="2 unread emails"', $withUnread);

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(0);
        });

        $withoutUnread = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('c360-quick-toolbar-actions-badge', $withoutUnread);
    }

    public function test_agent_avatar_shows_initials_and_neutral_fallback(): void
    {
        $agent = User::factory()->create([
            'first_name' => 'Gaurav',
            'last_name' => 'Kumar',
            'name' => 'Gaurav Kumar',
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $incident = $this->hardwareIncident(IncidentStatus::Open)[1];
        $incident->forceFill(['assigned_to_user_id' => $agent->id])->save();

        $assigned = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-ops-header-meta-item--agent', $assigned);
        $this->assertStringContainsString('c360-ops-agent-avatar-initials', $assigned);
        $this->assertStringContainsString('c360-ops-agent-avatar-image', $assigned);
        $this->assertMatchesRegularExpression(
            '/c360-ops-agent-avatar-initials[^>]*>\\s*G\\s*</',
            $assigned,
        );
        $this->assertStringContainsString('>Gaurav<', $assigned);

        $incident->forceFill(['assigned_to_user_id' => null])->save();

        $unassigned = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-ops-agent-avatar--fallback', $unassigned);
        $this->assertStringContainsString('c360-ops-agent-avatar-fallback-icon', $unassigned);
        $this->assertStringContainsString('>Unassigned<', $unassigned);
        $this->assertStringNotContainsString('c360-ops-agent-avatar-initials', $unassigned);
    }

    public function test_hardware_order_suppresses_generic_service_status_chips(): void
    {
        [$agent, $incident, $order] = $this->hardwareIncident(IncidentStatus::AwaitingProductDetails);

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('Awaiting Product Details', false)
            ->assertDontSee('Verification overdue', false)
            ->assertDontSee('Needs Attention', false);

        $chip = Customer360AgentLanguagePresenter::overdueAttentionChip(
            $incident->fresh()->load('order'),
            null,
            null,
            true,
        );

        $this->assertNull($chip);
        $this->assertNull($order->serial_number);
    }

    public function test_service_order_retains_status_and_health_chips(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-360-SERVICE-CHIP',
            'serial_number' => 'SN-CHIP',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_phone' => '9123456700',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Service chip case',
            'description' => 'Service chip case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Open', false)
            ->assertSee('Needs Attention', false);
    }

    /**
     * @return array{0: User, 1: Incident, 2: Order}
     */
    private function hardwareIncident(IncidentStatus $status): array
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RBP2460',
            'product_name' => 'MFS 110 L1',
            'device_model' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '9123456799',
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware compact header',
            'description' => 'Hardware case.',
            'status' => $status,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        return [$agent, $incident, $order];
    }
}
