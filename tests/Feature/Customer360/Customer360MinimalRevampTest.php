<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\TimelineEventType;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Customer360Service;
use App\Services\IncidentReferenceService;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360MinimalRevampTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_hardware_rbp_drawer_has_three_tabs_without_ira_or_device_section(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RBP-P30-64-REVAMP',
            'product_name' => 'MFS 110 L1',
            'device_model' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '9123456799',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware minimal revamp',
            'description' => 'Hardware case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $response = $this->actingAs($agent)->get(route('dashboard.service-cases.customer-360', $incident));

        $response->assertOk()
            ->assertSee('data-c360-stitch-header', false)
            ->assertSee('data-c360-stitch-card="activity"', false)
            ->assertSee('data-wallet-tab-url', false)
            ->assertDontSee('data-customer-360-tab="overview"', false)
            ->assertDontSee('data-customer-360-tab="ai-assistant"', false)
            ->assertDontSee('data-customer-360-executive-summary-lazy', false)
            ->assertDontSee('data-customer-360-ai-tab', false)
            ->assertDontSee('data-customer-360-device-section', false)
            ->assertDontSee('data-customer-360-section="health-card"', false)
            ->assertDontSee('data-c360-communication-section', false);
    }

    public function test_product_order_active_services_are_empty_in_drawer_data(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RBP-P30-64-SVC',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Services suppressed',
            'description' => 'Case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $data = app(Customer360Service::class)->drawerData($incident);

        $this->assertTrue($data['isProductOrder']);
        $this->assertSame([], $data['activeServices']);
    }

    public function test_missing_invoice_reason_is_injected_for_empty_invoice_state(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $orderId = 'RBP-P30-64-INV';
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'source_order_id' => $orderId,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Missing invoice copy',
            'description' => 'Case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $html = (string) $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($orderId, $html);
        $this->assertStringContainsString('data-c360-invoice-empty', $html);
    }

    public function test_email_invoice_actions_include_confirmation_dialog_markup(): void
    {
        [$agent, $incident] = $this->serviceCaseFixture();

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-c360-invoice-email-confirm', false);
    }

    public function test_timeline_unified_filters_use_four_chip_keys(): void
    {
        [$agent, $incident] = $this->serviceCaseFixture();

        $timelineHtml = (string) $this->actingAs($agent)
            ->getJson(route('dashboard.service-cases.customer-360.timeline', $incident))
            ->assertOk()
            ->json('html');

        $this->assertStringContainsString('data-timeline-filter-chip="messages_calls"', $timelineHtml);
        $this->assertStringContainsString('Messages &amp; Calls', $timelineHtml);
        $this->assertStringContainsString('data-timeline-filter-chip="system"', $timelineHtml);
        $this->assertStringNotContainsString('data-timeline-filter-chip="notifications"', $timelineHtml);
    }

    public function test_timeline_matches_filter_supports_messages_calls_and_system_buckets(): void
    {
        [, $incident] = $this->serviceCaseFixture();

        $events = app(Customer360TimelineService::class)
            ->forIncident($incident)
            ->groups
            ->flatMap(fn ($group) => $group->events);

        $caseCreated = $events->first(fn ($event) => $event->type === TimelineEventType::ServiceCaseCreated);

        $this->assertNotNull($caseCreated);
        $this->assertTrue($caseCreated->matchesFilter('system'));
        $this->assertFalse($caseCreated->matchesFilter('payments'));
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function serviceCaseFixture(): array
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-P30-64-SVC',
            'serial_number' => 'SN-P30-64',
            'product_name' => 'MFS 110 E3',
            'device_model' => 'MFS 110 E3',
            'customer_phone' => '9123456701',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Service case filter',
            'description' => 'Filter test.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        return [$agent, $incident];
    }
}
