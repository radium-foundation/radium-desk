<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Services\WhatsAppCloud\WhatsAppCloudWebhookProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppCloudPriorityBoostTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.offline_auto_reply_enabled' => false,
        ]);
    }

    public function test_inbound_whatsapp_on_active_rd_case_sets_high_priority(): void
    {
        $agent = User::factory()->create();
        $incident = $this->createOpenIncidentForPhone('9876543210', 'RD-WA-BOOST', $agent);
        $this->assertFalse($incident->high_priority);

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.BOOST1', self::WA_ID));

        $incident->refresh();
        $this->assertTrue($incident->high_priority);
    }

    public function test_spam_contact_inbound_does_not_set_high_priority(): void
    {
        $agent = User::factory()->create();
        $incident = $this->createOpenIncidentForPhone('9876543210', 'RD-WA-SPAM', $agent);

        WhatsAppCloudContact::query()->create([
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'is_spam' => true,
        ]);

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.SPAM1', self::WA_ID));

        $incident->refresh();
        $this->assertFalse($incident->high_priority);
    }

    public function test_inquiry_order_inbound_does_not_set_high_priority(): void
    {
        $agent = User::factory()->create();
        $incident = $this->createOpenIncidentForPhone('9876543210', 'INQ-WA-001', $agent);

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.INQ1', self::WA_ID));

        $incident->refresh();
        $this->assertFalse($incident->high_priority);
    }

    public function test_closed_only_order_does_not_set_high_priority(): void
    {
        $agent = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-WA-CLOSED',
            'serial_number' => 'SN-CL',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-CL',
            'customer_name' => 'Closed Customer',
            'customer_email' => 'closed@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Closed case',
            'description' => 'Closed.',
            'status' => IncidentStatus::Closed,
            'high_priority' => false,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.CLSD1', self::WA_ID));

        $incident->refresh();
        $this->assertFalse($incident->high_priority);
    }

    public function test_duplicate_wamid_does_not_double_boost_or_error(): void
    {
        $agent = User::factory()->create();
        $incident = $this->createOpenIncidentForPhone('9876543210', 'RD-WA-DUP', $agent);
        $processor = app(WhatsAppCloudWebhookProcessor::class);
        $payload = $this->webhookPayload('wamid.DUP1', self::WA_ID);

        $processor->process($payload);
        $incident->refresh();
        $this->assertTrue($incident->high_priority);

        $processor->process($payload);

        $this->assertSame(1, WhatsAppCloudMessage::query()->where('wamid', 'wamid.DUP1')->count());
        $incident->refresh();
        $this->assertTrue($incident->high_priority);
    }

    private function createOpenIncidentForPhone(string $phone, string $orderId, User $agent): Incident
    {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-'.$orderId,
            'customer_name' => 'Customer',
            'customer_email' => 'cust@example.com',
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'WA boost case',
            'description' => 'WA boost.',
            'status' => IncidentStatus::Open,
            'high_priority' => false,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function webhookPayload(string $wamid, string $from): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300'],
                        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Tester']]],
                        'messages' => [[
                            'id' => $wamid,
                            'from' => $from,
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Ping'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}