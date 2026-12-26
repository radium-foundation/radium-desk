<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Services\Inbox\InboxReplyLanguageDetector;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppInboxP20Test extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.offline_auto_reply_enabled' => false,
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_phase' => 'phase_1',
            'whatsapp_cloud.qa_auto_reply_max_per_thread_24h' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_auto_reply_messages_serialize_sender_as_ira(): void
    {
        $agent = User::factory()->create(['name' => 'Abhinav Jha']);

        $auto = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IRA.AUTO',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Auto text',
            'media_status' => 'none',
            'is_auto_reply' => true,
        ]);

        $human = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IRA.HUMAN',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Human text',
            'media_status' => 'none',
            'is_auto_reply' => false,
            'sent_by_user_id' => $agent->id,
        ]);
        $human->setRelation('sender', $agent);

        $service = app(WhatsAppCloudInboxService::class);
        $autoPayload = $this->invokeSerialize($service, $auto);
        $humanPayload = $this->invokeSerialize($service, $human);

        $this->assertSame('Ira', $autoPayload['sender_name']);
        $this->assertSame('Abhinav Jha', $humanPayload['sender_name']);
    }

    public function test_hinglish_detection_and_qa_015_hindi_reply_on_burst(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.QA15.HI']]], 200),
        ]);

        $detector = app(InboxReplyLanguageDetector::class);
        $this->assertSame('hi', $detector->detect('Uska model no MFS100 V54')['code']);
        $this->assertSame('hi', $detector->detect('Ye kya nahi chalega')['code']);
        $this->assertSame('en', $detector->detect('My MFS100 V54 is not working')['code']);

        $this->seedQa015Rule();

        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00'));

        $first = $this->inboundMessage('Uska model no MFS100 V54', 'wamid.BURST1', Carbon::parse('2026-12-19 12:00:00'));
        $second = $this->inboundMessage('Ye kya nahi chalega', 'wamid.BURST2', Carbon::parse('2026-12-19 12:00:05'));

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $this->assertFalse($service->processInboundMessage($first));
        $this->assertTrue($service->processInboundMessage($second));

        $outbound = WhatsAppCloudMessage::query()->where('wamid', 'wamid.QA15.HI')->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('biometric-devices/fingerprint-scanner', (string) $outbound->body);
        $this->assertStringContainsString('L0', (string) $outbound->body);
    }

    public function test_english_mfs100_message_gets_english_qa_015_reply(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.QA15.EN']]], 200),
        ]);

        $this->seedQa015Rule();
        $inbound = $this->inboundMessage('My MFS100 V54 is not working');

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));

        $outbound = WhatsAppCloudMessage::query()->where('wamid', 'wamid.QA15.EN')->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('L1-certified devices', (string) $outbound->body);
    }

    public function test_whatsapp_seed_qa_rules_command_is_idempotent(): void
    {
        $exitCode = Artisan::call('whatsapp:seed-qa-rules');
        $this->assertSame(0, $exitCode);
        $this->assertSame(24, WhatsAppAutoReplyRule::query()->count());

        WhatsAppAutoReplyRule::query()->where('code', 'QA-008')->update(['category' => 'Custom edited']);

        Artisan::call('whatsapp:seed-qa-rules');
        $this->assertSame('Custom edited', WhatsAppAutoReplyRule::query()->where('code', 'QA-008')->value('category'));

        Artisan::call('whatsapp:seed-qa-rules', ['--force' => true]);
        $this->assertSame('Driver & Installation Guide', WhatsAppAutoReplyRule::query()->where('code', 'QA-008')->value('category'));
        $this->assertSame(24, WhatsAppAutoReplyRule::query()->count());
    }

    public function test_internal_note_without_linked_case_persists_and_appears_in_timeline(): void
    {
        $agent = User::factory()->create(['name' => 'Note Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->inboundMessage('Hello from unknown', 'wamid.NOTE.UNLINKED', now()->subMinute());

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.note', self::WA_ID), ['body' => 'Thread-only internal note'])
            ->assertCreated()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('whatsapp_thread_notes', [
            'wa_id' => self::WA_ID,
            'body' => 'Thread-only internal note',
            'author_user_id' => $agent->id,
            'service_case_id' => null,
        ]);

        $markers = app(WhatsAppCloudInboxService::class)->threadMessages(self::WA_ID)['internal_note_markers'];
        $this->assertCount(1, $markers);
        $this->assertSame('Thread-only internal note', $markers[0]['body']);
        $this->assertSame('Note Agent', $markers[0]['author_name']);
    }

    public function test_internal_note_with_linked_case_syncs_remark_and_thread_note(): void
    {
        $agent = User::factory()->create(['name' => 'Linked Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-P20-NOTE',
            'serial_number' => 'SN-P20',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-P20',
            'customer_name' => 'P20 Cust',
            'customer_email' => 'p20@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::WhatsApp,
            'title' => 'WA note P20',
            'description' => 'WA note P20',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $this->inboundMessage('Need help', 'wamid.NOTE.LINKED', now()->subMinute());

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.note', self::WA_ID), ['body' => 'Linked case note'])
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_thread_notes', [
            'wa_id' => self::WA_ID,
            'body' => 'Linked case note',
            'service_case_id' => $incident->id,
        ]);

        $this->assertDatabaseHas('remarks', [
            'remarkable_type' => $incident->getMorphClass(),
            'remarkable_id' => $incident->id,
            'body' => 'Linked case note',
        ]);
    }

    private function seedQa015Rule(): void
    {
        Artisan::call('whatsapp:seed-qa-rules', ['--force' => true]);
        WhatsAppAutoReplyRule::query()->where('code', 'QA-015')->update(['is_approved' => true]);
    }

    private function inboundMessage(string $body, string $wamid = 'wamid.IN.P20', ?Carbon $createdAt = null): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'created_at' => $createdAt ?? now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function invokeSerialize(WhatsAppCloudInboxService $service, WhatsAppCloudMessage $message): array
    {
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('serializeMessage');
        $method->setAccessible(true);

        return $method->invoke($service, $message);
    }
}