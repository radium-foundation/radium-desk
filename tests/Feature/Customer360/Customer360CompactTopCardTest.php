<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\CustomerOrderHistory\CustomerOrderHistoryService;
use App\Services\IncidentReferenceService;
use App\Enums\ServiceCaseCloseNotificationPreference;
use App\Enums\ServiceCaseCloseReasonForClosing;
use App\Models\ServiceCaseCloseOutcome;
use App\Services\UniversalSearchService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360CompactTopCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_merged_top_card_renders_status_device_other_orders_and_removes_standalone_order_history(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $owner = Order::query()->create([
            'order_id' => 'RD3499986',
            'customer_phone' => '9111111111',
            'serial_number' => '9479908',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $renewal = Order::query()->create([
            'order_id' => 'RDS16542',
            'customer_phone' => '9111111111',
            'serial_number' => null,
            'product_name' => 'AST300 L1',
            'device_model' => 'AST300 L1',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        CommerceOrder::query()->create([
            'order_no' => 'CO-RDS16542',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDS16542',
            'source_order_id' => 'RDS16542',
            'idempotency_key' => 'statutory:rdservice_in:commerce_order:RDS16542',
            'payload_hash' => 'hash-rds16542',
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'metadata' => ['serial_no' => '9479908'],
            'support_order_id' => $renewal->id,
            'seller_gstin' => '19AABCR0000A1Z5',
            'place_of_supply_state' => 'West Bengal',
            'received_at' => now(),
        ]);

        $incident = Incident::query()->create([
            'order_id' => $owner->id,
            'order_record_id' => $owner->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Activation help',
            'description' => 'Activation help.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-c360-stitch-card="context"', $html);
        $this->assertStringContainsString('c360-compact-status-bar', $html);
        $this->assertStringContainsString('data-c360-other-orders-strip', $html);
        $this->assertStringContainsString('title="RD Service ·', $html);
        $this->assertStringContainsString('RDS16542', $html);
        $this->assertStringContainsString('9479908', $html);
        $this->assertStringNotContainsString('data-c360-stitch-card="order-history"', $html);
        $this->assertStringNotContainsString('>Order history<', $html);
        $this->assertStringNotContainsString('>Product &amp; service<', $html);
        $this->assertStringNotContainsString('>Reported issue<', $html);
    }

    public function test_commerce_serial_fallback_surfaces_in_history_and_universal_search(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $owner = Order::query()->create([
            'order_id' => 'RD3499986',
            'customer_phone' => '9222222222',
            'serial_number' => '9479908',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $renewal = Order::query()->create([
            'order_id' => 'RDS16542',
            'customer_phone' => '9222222222',
            'serial_number' => null,
            'product_name' => 'AST300 L1',
            'device_model' => 'AST300 L1',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        CommerceOrder::query()->create([
            'order_no' => 'CO-RDS16542-B',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDS16542',
            'source_order_id' => 'RDS16542',
            'idempotency_key' => 'statutory:rdservice_in:commerce_order:RDS16542-B',
            'payload_hash' => 'hash-rds16542-b',
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'metadata' => ['serial_no' => '9479908'],
            'support_order_id' => $renewal->id,
            'seller_gstin' => '19AABCR0000A1Z5',
            'place_of_supply_state' => 'West Bengal',
            'received_at' => now(),
        ]);

        $ownerIncident = Incident::query()->create([
            'order_id' => $owner->id,
            'order_record_id' => $owner->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Owner case',
            'description' => 'Owner case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $renewalIncident = Incident::query()->create([
            'order_id' => $renewal->id,
            'order_record_id' => $renewal->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Renewal case',
            'description' => 'Renewal case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $history = app(CustomerOrderHistoryService::class)->historyForContext(
            serialNumber: '9479908',
            highlightOrderDbId: $owner->id,
        );

        $historyOrderIds = array_column($history['orders'], 'order_id');
        $this->assertContains('RD3499986', $historyOrderIds);
        $this->assertContains('RDS16542', $historyOrderIds);

        $renewalRow = collect($history['orders'])->firstWhere('order_id', 'RDS16542');
        $this->assertSame('9479908', $renewalRow['serial_number'] ?? null);

        $matches = app(UniversalSearchService::class)->search($agent, '9479908');
        $matchedOrderIds = $matches->map(fn (Incident $case): ?string => $case->order?->order_id)->filter()->values()->all();

        $this->assertContains('RD3499986', $matchedOrderIds);
        $this->assertContains('RDS16542', $matchedOrderIds);
        $this->assertContains($ownerIncident->id, $matches->pluck('id')->all());
        $this->assertContains($renewalIncident->id, $matches->pluck('id')->all());
    }

    public function test_closed_case_status_bar_uses_compact_closed_line(): void
    {
        $agent = User::factory()->create(['first_name' => 'Avinash', 'last_name' => 'Jha', 'name' => 'Avinash Jha']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD360CLOSED',
            'customer_phone' => '9333333333',
            'serial_number' => 'SN-CLOSED',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'order_record_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Closed issue',
            'description' => 'Closed issue.',
            'status' => IncidentStatus::Closed,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        ServiceCaseCloseOutcome::query()->create([
            'incident_id' => $incident->id,
            'reason_for_closing' => ServiceCaseCloseReasonForClosing::IssueResolved,
            'resolution_type' => null,
            'metadata' => null,
            'closing_summary' => 'Done',
            'notification_preference' => ServiceCaseCloseNotificationPreference::No,
            'closed_by' => $agent->id,
            'closed_at' => now(),
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-compact-status-bar--closed', $html);
        $this->assertStringContainsString('Closed ·', $html);
        $this->assertStringContainsString('Avinash', $html);
        $this->assertStringNotContainsString('c360-commercial-state--success', $html);
    }

    public function test_hardware_drawer_hides_cashfree_placeholder_status_and_keeps_shipment_and_other_orders_in_top_card(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $highlight = Order::query()->create([
            'order_id' => 'RBP3700',
            'customer_phone' => '9000003700',
            'serial_number' => 'SN-3700',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $other = Order::query()->create([
            'order_id' => 'RDS10875',
            'customer_phone' => '9000003700',
            'serial_number' => '9641340',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'payment_amount' => 499,
            'payment_method' => 'UPI',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $highlight->id,
            'order_record_id' => $highlight->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Cashfree,
            'title' => 'Cashfree payment — RBP3700',
            'description' => 'Automatically created from Cashfree payment webhook. Awaiting product details.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        Incident::query()->create([
            'order_id' => $other->id,
            'order_record_id' => $other->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Renewal',
            'description' => 'Renewal.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Cashfree payment — RBP3700', $html);
        $this->assertStringNotContainsString('c360-compact-status-bar', $html);
        $this->assertStringContainsString('data-c360-stitch-card="context"', $html);
        $this->assertStringContainsString('data-c360-other-orders-strip', $html);
        $this->assertStringContainsString('RDS10875', $html);
        $this->assertStringContainsString('Shipment details', $html);
        $this->assertStringContainsString('data-c360-stitch-card="shipment"', $html);

        $context = strpos($html, 'data-c360-stitch-card="context"');
        $payment = strpos($html, 'data-c360-stitch-card="payment"');
        $this->assertNotFalse($context);
        $this->assertNotFalse($payment);
        $this->assertLessThan($payment, strpos($html, 'data-c360-stitch-card="shipment"', $context));
    }
}