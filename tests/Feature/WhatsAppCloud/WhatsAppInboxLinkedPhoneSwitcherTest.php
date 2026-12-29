<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppInboxLinkedPhoneSwitcherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
        ]);
    }

    public function test_secondary_thread_renders_primary_switcher_and_cross_phone_template_note_without_merging_composers(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RDS22198',
            'serial_number' => '10500255',
            'product_name' => 'RD Service',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-RDS22198',
            'customer_name' => 'R THIPPESWAMY',
            'customer_email' => 'primary@example.com',
            'customer_phone' => '8886340672',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'RDS22198',
            'description' => 'Linked secondary phone.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        WhatsAppCloudContact::query()->create([
            'wa_id' => '919951513531',
            'customer_phone' => '9951513531',
            'linked_order_id' => 'RDS22198',
            'linked_customer_phone' => '8886340672',
            'linked_incident_id' => $incident->id,
            'linked_at' => now(),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PRIMARY-GUIDE',
            'phone_number_id' => '555666777',
            'wa_id' => '918886340672',
            'customer_phone' => '8886340672',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'driver_installation_guide',
            'media_status' => 'none',
            'delivery_status' => 'read',
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.SECONDARY-IN',
            'phone_number_id' => '555666777',
            'wa_id' => '919951513531',
            'customer_phone' => '9951513531',
            'contact_name' => 'Alt Phone',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hi I need help with order RDS22198',
            'media_status' => 'none',
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PRIMARY-IN',
            'phone_number_id' => '555666777',
            'wa_id' => '918886340672',
            'customer_phone' => '8886340672',
            'contact_name' => 'Primary Phone',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Primary thread only message',
            'media_status' => 'none',
        ]);

        WhatsAppTemplateDispatch::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'triggered_by_user_id' => $agent->id,
            'template_key' => 'driver_installation_guide',
            'template_name' => 'driver_installation_guide',
            'template_display_name' => 'Driver Installation Guide',
            'template_purpose' => 'Driver Installation Guide',
            'trigger_source' => WhatsAppTemplateTriggerSource::Automation,
            'status' => WhatsAppTemplateDispatchStatus::Sent,
            'customer_phone' => '8886340672',
            'dispatched_at' => now()->subMinutes(10),
        ]);

        $secondary = $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => '919951513531', 'tab' => 'customers', 'needs_reply' => '0']));

        $secondary->assertOk();
        $secondary->assertSee('⇄ Primary: +91 88863 40672', false);
        $secondary->assertSee('Driver Installation Guide', false);
        $secondary->assertSee('sent to Primary +91 88863 40672', false);
        $secondary->assertDontSee('`Driver Installation Guide`', false);
        $secondary->assertSee('Read', false);
        $secondary->assertSee('Hi I need help with order RDS22198', false);
        $secondaryHtml = (string) $secondary->getContent();
        $this->assertSame(1, preg_match('/id="waInboxMessages".*?wa-inbox-composer-shell/s', $secondaryHtml, $secondaryChat));
        $this->assertStringNotContainsString('Primary thread only message', $secondaryChat[0]);
        $secondary->assertSee('wa-inbox-composer-shell', false);
        $secondary->assertSee(route('whatsapp-cloud.inbox', ['wa_id' => '918886340672']), false);

        $primary = $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => '918886340672', 'tab' => 'customers', 'needs_reply' => '0']));

        $primary->assertOk();
        $primary->assertSee('⇄ Alt: +91 99515 13531', false);
        $primary->assertSee('Primary thread only message', false);
        $primaryHtml = (string) $primary->getContent();
        $this->assertSame(1, preg_match('/id="waInboxMessages".*?wa-inbox-composer-shell/s', $primaryHtml, $primaryChat));
        $this->assertStringNotContainsString('Hi I need help with order RDS22198', $primaryChat[0]);
        $primary->assertSee('wa-inbox-composer-shell', false);
    }
}
