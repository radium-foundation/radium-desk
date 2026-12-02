<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360DrawerDedupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_service_order_places_facts_in_canonical_sections_only(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-DEDUP-001',
            'serial_number' => 'SN-DEDUP-001',
            'product_name' => 'MFS 110 E3',
            'device_model' => 'MFS 110 E3',
            'customer_name' => 'Dedup Customer',
            'customer_phone' => '9123456701',
            'service_history' => ['1 Year Unlimited'],
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Dedup case',
            'description' => 'Dedup.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'c360-device-card-row-label">Service Plan'));
        $this->assertStringContainsString('1Y U', $html);
        $this->assertStringNotContainsString('c360-ops-header-meta-label">Product', $html);
        $this->assertStringNotContainsString('c360-ops-header-meta-label">Serial', $html);
        $this->assertStringContainsString('c360-snapshot-field-label', $html);
        $this->assertStringContainsString('Warranty', $html);
        $this->assertStringContainsString('AMC', $html);
        $this->assertStringContainsString('data-customer-360-section="active-services"', $html);
        $this->assertStringContainsString('RD Service', $html);
        $this->assertStringNotContainsString('customer-360-service-badge-label">Service Plan', $html);
        $this->assertStringNotContainsString('customer-360-service-badge-label">Warranty', $html);
        $this->assertStringNotContainsString('customer-360-service-badge-label">AMC', $html);
    }

    public function test_hardware_order_keeps_header_order_and_customer_context(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RBP-DEDUP-99',
            'product_name' => 'MFS 110 L1',
            'customer_name' => 'Hardware Dedup',
            'customer_phone' => '9123456798',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware dedup',
            'description' => 'Hardware.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('c360-ops-header-meta-label">Customer', $html);
        $this->assertStringContainsString('Hardware Dedup', $html);
        $this->assertStringContainsString('c360-ops-header-meta-label">Order', $html);
        $this->assertStringNotContainsString('data-customer-360-section="device"', $html);
    }
}
