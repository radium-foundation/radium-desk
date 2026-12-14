<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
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
        $this->withoutVite();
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

    public function test_inbox_returns_200_for_wa_id_with_zero_cloud_messages_while_another_thread_exists(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P18-OTHER-THREAD',
            'phone_number_id' => '100',
            'wa_id' => '919111111111',
            'customer_phone' => '9111111111',
            'contact_name' => 'Existing Thread',
            'direction' => 'inbound',
            'body' => 'Already chatting',
            'message_type' => 'text',
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);

        $order = Order::query()->create([
            'order_id' => 'RB-P18-EMPTY',
            'serial_number' => 'SN-P18-EMPTY',
            'product_name' => 'MSO E3',
            'device_model' => 'MSO E3',
            'customer_name' => 'Never Chatted P18',
            'customer_phone' => '8099744244',
            'customer_email' => 'p18-empty@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Empty WA thread P18',
            'description' => 'Empty WA thread P18.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $this->assertSame(0, WhatsAppCloudMessage::query()->where('wa_id', '918099744244')->count());

        $queries = [
            ['wa_id' => '918099744244', 'needs_reply' => '1'],
            ['wa_id' => '918099744244'],
            ['wa_id' => '918099744244', 'needs_reply' => '0'],
            ['wa_id' => '918099744244', 'needs_reply' => '1', 'owner' => 'mine', 'tab' => 'customers'],
            ['wa_id' => '918099744244', 'needs_reply' => '1', 'owner' => 'all'],
            ['wa_id' => '918099744244', 'needs_reply' => '1', 'owner' => 'unassigned'],
        ];

        foreach ($queries as $query) {
            $html = $this->actingAs($agent)
                ->get(route('whatsapp-cloud.inbox', $query))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('data-active-thread="918099744244"', $html);
            $this->assertStringContainsString('data-wa-active-id="918099744244"', $html);
            $this->assertStringContainsString('Never Chatted P18', $html);
            $this->assertStringContainsString('RB-P18-EMPTY', $html);
            $this->assertStringContainsString('id="waTemplatesExpiredBtn"', $html);
            $this->assertStringContainsString('Send a Template', $html);
        }
    }
}
