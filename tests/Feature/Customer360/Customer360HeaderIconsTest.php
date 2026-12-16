<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Customer360Service;
use App\Services\IncidentReferenceService;
use App\Services\IncomingEmail\IncomingEmailWorkspaceReadState;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Customer360HeaderIconsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['whatsapp_cloud.enabled' => true]);
    }

    public function test_operations_header_renders_icon_only_controls_and_customer_shortcuts(): void
    {
        [$agent, $incident] = $this->serviceIncident(extraOrders: 1);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P9-HEADER-1',
            'phone_number_id' => '100',
            'wa_id' => '919876543211',
            'customer_phone' => '9876543211',
            'direction' => 'inbound',
            'body' => 'Hello',
            'message_type' => 'text',
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-stitch-status-control--icon-only', $html);
        $this->assertStringContainsString('title="Status: Open"', $html);
        $this->assertStringContainsString('c360-stitch-attention-icon', $html);
        $this->assertStringContainsString('aria-label="Needs Attention"', $html);
        $this->assertStringContainsString('c360-header-divider', $html);
        $this->assertStringContainsString('c360-header-shortcut--whatsapp', $html);
        $this->assertStringContainsString('c360-header-shortcut--email', $html);
        $this->assertStringContainsString('c360-header-shortcut--orders', $html);
        $this->assertStringContainsString('data-c360-snapshot-action="open-timeline"', $html);
        $this->assertStringContainsString('data-c360-email-open', $html);
        $this->assertStringNotContainsString('WhatsApp Chat', $html);
        $this->assertStringNotContainsString('>Open</button>', $html);
        $this->assertStringNotContainsString('>Needs Attention<', $html);
        $this->assertStringNotContainsString('c360-quick-toolbar-actions-badge', $html);
    }

    public function test_shortcut_badges_render_only_for_positive_counts(): void
    {
        [$agent, $incident] = $this->serviceIncident(extraOrders: 1);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P9-HEADER-2',
            'phone_number_id' => '100',
            'wa_id' => '919876543211',
            'customer_phone' => '9876543211',
            'direction' => 'inbound',
            'body' => 'Need help',
            'message_type' => 'text',
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(3);
        });

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-icon-sup-badge', $html);
        $this->assertStringContainsString('title="Email (3 unreplied)"', $html);
        $this->assertStringContainsString('title="Total Orders (2)"', $html);
        $this->assertStringContainsString('c360-icon-sup-badge--info', $html);

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(0);
        });

        $empty = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('title="Email (0 unreplied)"', $empty);
    }

    public function test_orders_shortcut_is_hidden_when_customer_has_at_most_one_order(): void
    {
        [$agent, $incident] = $this->serviceIncident(extraOrders: 0, highPriority: false);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('c360-header-shortcut--orders', $html);
        $this->assertStringNotContainsString('c360-icon-sup-badge--info', $html);
    }

    public function test_orders_shortcut_renders_with_info_badge_when_customer_has_two_or_more_orders(): void
    {
        [$agent, $incident] = $this->serviceIncident(extraOrders: 1, highPriority: false);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-header-shortcut--orders', $html);
        $this->assertStringContainsString('c360-icon-sup-badge--info', $html);
        $this->assertStringContainsString('title="Total Orders (2)"', $html);
    }

    public function test_high_priority_flag_hidden_when_closed_with_no_unreplied_whatsapp_or_email(): void
    {
        [$agent, $incident] = $this->serviceIncident(
            status: IncidentStatus::Closed,
            highPriority: true,
        );

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(0);
        });

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('c360-stitch-priority-flag', $html);
        $this->assertStringNotContainsString('Priority: High', $html);
    }

    public function test_high_priority_flag_visible_when_case_is_open(): void
    {
        [$agent, $incident] = $this->serviceIncident(
            status: IncidentStatus::Open,
            highPriority: true,
        );

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-stitch-priority-flag', $html);
        $this->assertStringContainsString('aria-label="Priority: High"', $html);
    }

    public function test_high_priority_flag_remains_visible_when_closed_with_unreplied_whatsapp(): void
    {
        [$agent, $incident] = $this->serviceIncident(
            status: IncidentStatus::Closed,
            highPriority: true,
        );

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P11-FLAG-CLOSED-WA',
            'phone_number_id' => '100',
            'wa_id' => '919876543211',
            'customer_phone' => '9876543211',
            'direction' => 'inbound',
            'body' => 'Still waiting',
            'message_type' => 'text',
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(0);
        });

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-stitch-priority-flag', $html);
    }

    public function test_high_priority_flag_remains_visible_when_closed_with_unreplied_email(): void
    {
        [$agent, $incident] = $this->serviceIncident(
            status: IncidentStatus::Closed,
            highPriority: true,
        );

        $this->mock(IncomingEmailWorkspaceReadState::class, function ($mock): void {
            $mock->shouldReceive('unreadInboundCount')->andReturn(2);
        });

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-stitch-priority-flag', $html);
        $this->assertStringContainsString('title="Email (2 unreplied)"', $html);
    }

    public function test_closed_case_hides_needs_attention_while_open_cases_keep_it(): void
    {
        [$agent, $closed] = $this->serviceIncident(
            status: IncidentStatus::Closed,
            highPriority: false,
        );

        $openOrder = Order::query()->create([
            'order_id' => 'RD-P9-HEADER-OPEN',
            'serial_number' => 'SN-P9-OPEN',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Header Icons Buyer',
            'customer_phone' => '9876543211',
            'customer_email' => 'header-icons@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $open = Incident::query()->create([
            'order_id' => $openOrder->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Still open',
            'description' => 'Open sibling case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
            'high_priority' => false,
        ]);

        $this->assertFalse(Schema::hasColumn('incidents', 'needs_attention'));

        $closedHtml = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $closed))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('aria-label="Needs Attention"', $closedHtml);
        $this->assertStringNotContainsString('c360-stitch-attention-icon--attention', $closedHtml);

        $openHtml = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $open))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('aria-label="Needs Attention"', $openHtml);
        $this->assertStringContainsString('c360-stitch-attention-icon--attention', $openHtml);

        $closed->update(['status' => IncidentStatus::Open->value]);

        $reopenedHtml = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $closed->fresh()))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('aria-label="Needs Attention"', $reopenedHtml);
    }

    public function test_whatsapp_header_icon_links_directly_to_inbox_when_cloud_enabled_without_prior_chat(): void
    {
        [$agent, $incident] = $this->serviceIncident(extraOrders: 0, highPriority: false);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $expectedInboxUrl = route('whatsapp-cloud.inbox', ['wa_id' => '919876543211']);

        $this->assertStringContainsString($expectedInboxUrl, $html);

        if (preg_match('/<div class="c360-header-shortcuts"[^>]*>(.*?)<\/div>\s*<div class="c360-stitch-header-row-end">/s', $html, $matches) !== 1) {
            $this->fail('Expected Customer 360 header shortcuts block in drawer HTML.');
        }

        $shortcuts = $matches[1];
        $this->assertStringContainsString('c360-header-shortcut--whatsapp', $shortcuts);
        $this->assertStringContainsString('href="'.$expectedInboxUrl.'"', $shortcuts);
        $this->assertStringNotContainsString('data-c360-whatsapp-open', $shortcuts);
    }

    public function test_drawer_data_includes_header_count_fields(): void
    {
        [$agent, $incident] = $this->serviceIncident(extraOrders: 1);

        $this->actingAs($agent);

        $drawer = app(Customer360Service::class)->drawerData($incident->fresh()->load('order'));

        $this->assertArrayHasKey('whatsappUnrepliedCount', $drawer);
        $this->assertArrayHasKey('emailUnrepliedCount', $drawer);
        $this->assertArrayHasKey('totalOrdersCount', $drawer);
        $this->assertSame(2, (int) $drawer['totalOrdersCount']);
        $this->assertGreaterThanOrEqual(0, (int) $drawer['whatsappUnrepliedCount']);
        $this->assertGreaterThanOrEqual(0, (int) $drawer['emailUnrepliedCount']);
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function serviceIncident(
        int $extraOrders = 0,
        IncidentStatus $status = IncidentStatus::Open,
        bool $highPriority = true,
    ): array {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $phone = '9876543211';

        $order = Order::query()->create([
            'order_id' => 'RD-P9-HEADER-1',
            'serial_number' => 'SN-P9',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Header Icons Buyer',
            'customer_phone' => $phone,
            'customer_email' => 'header-icons@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        for ($i = 0; $i < $extraOrders; $i++) {
            Order::query()->create([
                'order_id' => 'RD-P9-HEADER-'.($i + 2),
                'serial_number' => 'SN-P9-'.$i,
                'product_name' => 'MFS 110',
                'device_model' => 'MFS 110',
                'customer_name' => 'Header Icons Buyer',
                'customer_phone' => $phone,
                'customer_email' => 'header-icons@example.com',
                'status' => 'active',
                'created_by' => $agent->id,
            ]);
        }

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Header icons case',
            'description' => 'Header icons case.',
            'status' => $status,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
            'high_priority' => $highPriority,
        ]);

        return [$agent, $incident];
    }
}
