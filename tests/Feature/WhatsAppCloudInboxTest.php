<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppCloudInboxTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'r2.endpoint' => 'https://abc123.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'TESTACCESSKEY',
            'r2.secret_access_key' => 'TESTSECRETKEY',
            'r2.region' => 'auto',
        ]);
    }

    public function test_guest_is_redirected_and_disabled_feature_returns_404(): void
    {
        $this->get(route('whatsapp-cloud.inbox'))->assertRedirect(route('login'));

        config(['whatsapp_cloud.enabled' => false]);

        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($user)->get(route('whatsapp-cloud.inbox'))->assertNotFound();
    }

    public function test_inbox_lists_threads_search_filters_and_renders_media_thumbnail_for_document_png(): void
    {
        $user = $this->agent();

        $this->seedInbound(self::WA_ID, 'wamid.IN1', 'Hello', now()->subMinutes(5));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT1',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Ravi Test',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Reply',
            'media_status' => 'none',
            'delivery_status' => 'sent',
        ]);

        $imageDoc = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.DOCIMG',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Ravi Test',
            'direction' => 'inbound',
            'message_type' => 'document',
            'body' => null,
            'media_mime' => 'image/png',
            'media_filename' => 'scan.png',
            'media_r2_key' => 'whatsapp/2026/scan.png',
            'media_size_bytes' => 2048,
            'media_status' => 'synced',
            'delivery_status' => null,
        ]);

        $otherWa = '919111222333';
        $this->seedInbound($otherWa, 'wamid.OTHER', 'Other person', now(), 'Other Person', '9111222333');

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));

        $response->assertOk();
        $response->assertSee('Ravi Test', false);
        $response->assertSee('Hello', false);
        $response->assertSee(route('whatsapp-cloud.media', $imageDoc), false);

        $searchResponse = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['search' => 'Other']));
        $searchResponse->assertOk();
        $searchResponse->assertSee('Other Person', false);
        $searchResponse->assertDontSee('Ravi Test', false);
    }

    public function test_reply_succeeds_within_24h_window_and_persists_outbound(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUTBOUND2']],
            ], 200),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.FRESH', 'Need help', now()->subHour());

        $this->actingAs($user)
            ->post(route('whatsapp-cloud.threads.reply', self::WA_ID), ['body' => 'On it'])
            ->assertRedirect(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.OUTBOUND2',
            'wa_id' => self::WA_ID,
            'direction' => 'outbound',
            'body' => 'On it',
        ]);
    }

    public function test_reply_blocked_when_last_inbound_older_than_24_hours(): void
    {
        Http::fake();

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.OLD', 'Old msg', now()->subHours(30));

        $response = $this->actingAs($user)
            ->postJson(route('whatsapp-cloud.threads.reply', self::WA_ID), ['body' => 'Too late']);

        $response->assertUnprocessable();
        $response->assertJsonFragment(['body' => ['The 24-hour free reply window has expired for this contact. Template messages will be available in a later release.']]);

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_media_redirects_when_synced_and_404_when_not_synced(): void
    {
        $user = $this->agent();

        $synced = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.SYNC',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_mime' => 'image/jpeg',
            'media_r2_key' => 'whatsapp/2026/wamid.SYNC.jpg',
            'media_status' => 'synced',
        ]);

        $redirect = $this->actingAs($user)->get(route('whatsapp-cloud.media', $synced));
        $redirect->assertRedirect();
        $this->assertStringContainsString('wamid.SYNC.jpg', (string) $redirect->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $redirect->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $redirect->headers->get('Cache-Control'));

        $pending = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PEND',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'pending',
        ]);

        $this->actingAs($user)->get(route('whatsapp-cloud.media', $pending))->assertNotFound();

        $expired = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.EXP',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'expired',
            'media_r2_key' => 'whatsapp/expired.jpg',
        ]);

        $this->actingAs($user)->get(route('whatsapp-cloud.media', $expired))->assertNotFound();
    }

    public function test_customer_360_shows_whatsapp_chat_link_when_messages_exist(): void
    {
        $agent = $this->agent();

        $order = Order::query()->create([
            'order_id' => 'RD-WA-LINK',
            'serial_number' => 'SN-WA',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-WA',
            'customer_name' => 'WA Customer',
            'customer_email' => 'wa@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'WA case',
            'description' => 'WA case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.C360', 'Ping', now(), 'WA Customer', '9876543210');

        $response = $this->actingAs($agent)->get(route('dashboard.service-cases.customer-360', $incident));

        $response->assertOk();
        $response->assertSee('WhatsApp Chat', false);
        $response->assertSee(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]), false);
    }

    private function agent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function seedInbound(
        string $waId,
        string $wamid,
        string $body,
        Carbon $at,
        ?string $contactName = 'Ravi Test',
        string $customerPhone = '9876543210',
    ): WhatsAppCloudMessage {
        Carbon::setTestNow($at);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => $customerPhone,
            'contact_name' => $contactName,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        Carbon::setTestNow();

        return $message;
    }
}