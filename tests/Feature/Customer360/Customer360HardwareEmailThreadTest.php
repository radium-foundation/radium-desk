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

class Customer360HardwareEmailThreadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
    }

    public function test_hardware_recent_conversations_email_button_has_a_thread_url(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RDE900441',
            'serial_number' => 'SN-RDE-441',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Hardware Customer',
            'customer_email' => 'hardware@example.com',
            'customer_phone' => '9811111111',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware conversation',
            'description' => 'Hardware conversation.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('data-c360-stitch-card="product"', $html);
        $this->assertStringContainsString('data-c360-stitch-card="conversations"', $html);
        $this->assertStringContainsString('title="Email thread &amp; compose"', $html);
        $this->assertStringContainsString(
            'data-c360-email-thread-url="'.route('dashboard.service-cases.email-thread', $incident).'"',
            $html,
        );
        $this->assertStringContainsString('data-c360-email-order-id="RDE900441"', $html);
        $this->assertStringContainsString('data-c360-whatsapp-interakt-url="https://app.interakt.ai"', $html);
        $this->assertStringContainsString('data-service-case-whatsapp-panel', $html);

        $modal = view('customer-360.partials.service-case-email-modal')->render();
        $this->assertStringContainsString('data-sc-email-template', $modal);
        $this->assertStringContainsString('Order Confirmation / Status Update', $modal);
        $this->assertStringContainsString('RD Service Activation / Serial Required', $modal);
        $this->assertStringContainsString('Refund / Wallet Update', $modal);
    }
}
