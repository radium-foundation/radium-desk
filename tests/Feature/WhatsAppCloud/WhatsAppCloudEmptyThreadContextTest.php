<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppCloudEmptyThreadContextTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543211';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['whatsapp_cloud.enabled' => true]);
    }

    public function test_thread_messages_populates_desk_context_when_customer_has_no_whatsapp_messages(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-P16-EMPTY-1',
            'serial_number' => 'SN-P16',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Never Chatted Buyer',
            'customer_phone' => '9876543211',
            'customer_email' => 'never-chatted@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Empty WA thread',
            'description' => 'Empty WA thread.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $payload = app(WhatsAppCloudInboxService::class)->threadMessages(self::WA_ID);

        $this->assertFalse($payload['within_24h_window']);
        $this->assertSame('Never Chatted Buyer', $payload['contact_name']);
        $this->assertSame(
            route('dashboard.service-cases.customer-360', $incident),
            $payload['customer_360_url'],
        );
        $this->assertSame('Never Chatted Buyer', $payload['template_context']['customer_name']);
        $this->assertSame('RD-P16-EMPTY-1', $payload['template_context']['order_id']);
    }
}