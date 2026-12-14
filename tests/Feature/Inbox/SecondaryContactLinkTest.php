<?php

namespace Tests\Feature\Inbox;

use App\Enums\IntakeChannel;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\SecondaryContactLinkService;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;

class SecondaryContactLinkTest extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->disableRequestForgeryProtection();

        config([
            'whatsapp_cloud.enabled' => true,
            'inbound_email.enabled' => true,
            'inbound_email.inbox.not_before' => '2026-01-01 00:00:00',
        ]);
    }

    public function test_whatsapp_auto_link_moves_unknown_thread_to_customers_without_changing_order_phone(): void
    {
        $order = Order::factory()->create([
            'order_id' => 'RDS10713',
            'customer_phone' => '8888777766',
        ]);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUTO',
            'phone_number_id' => '100',
            'wa_id' => '919999888877',
            'customer_phone' => '9999888877',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Please check order RDS10713',
            'media_status' => 'none',
        ]);

        $this->assertTrue(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($message));

        $this->assertSame('8888777766', $order->fresh()->customer_phone);

        $contact = WhatsAppCloudContact::query()->where('wa_id', '919999888877')->first();
        $this->assertNotNull($contact);
        $this->assertSame('RDS10713', $contact->linked_order_id);
        $this->assertFalse($contact->auto_link_suppressed);

        $bucket = app(WhatsAppCloudInboxService::class)->tabForWaId('919999888877');
        $this->assertSame('customers', $bucket);
    }

    public function test_manual_link_and_invalid_order_code_returns_422(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Order::factory()->create(['order_id' => 'RDS20001', 'customer_phone' => '7000000001']);

        try {
            app(SecondaryContactLinkService::class)->linkWhatsAppContact('919888777666', 'RDS-NOPE', $agent->id);
            $this->fail('Expected validation failure for invalid order code.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('order_code', $exception->errors());
        }

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.contacts.link', ['waId' => '919888777666']), [
                'order_code' => 'RDS20001',
            ])
            ->assertOk();

        $contact = WhatsAppCloudContact::query()->where('wa_id', '919888777666')->first();
        $this->assertSame('RDS20001', $contact?->linked_order_id);
    }

    public function test_manual_email_link_works(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Order::factory()->create([
            'order_id' => 'RDS30001',
            'customer_email' => 'buyer@example.com',
        ]);

        $this->createEmailMessage('thr-sec', 'secondary@example.com', 'Question about my order');

        $this->actingAs($agent)
            ->postJson(route('email-inbox.contacts.link'), [
                'sender_email' => 'secondary@example.com',
                'order_code' => 'RDS30001',
            ])
            ->assertOk();

        app(EmailInboxService::class)->forgetNeedsReplyCache();

        $payload = app(EmailInboxService::class)->threads(needsReplyOnly: false);
        $thread = collect($payload['threads'])->firstWhere('thread_id', 'thr-sec');
        $this->assertSame('customers', $thread['bucket'] ?? null);
    }

    public function test_unlink_suppresses_future_auto_link(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Order::factory()->create(['order_id' => 'RDS10713', 'customer_phone' => '8888777766']);

        $waId = '919111222333';
        $service = app(SecondaryContactLinkService::class);
        $service->linkWhatsAppContact($waId, 'RDS10713', $agent->id);

        $this->actingAs($agent)
            ->deleteJson(route('whatsapp-cloud.contacts.unlink', ['waId' => $waId]))
            ->assertOk();

        $contact = WhatsAppCloudContact::query()->where('wa_id', $waId)->first();
        $this->assertNull($contact?->linked_order_id);
        $this->assertTrue($contact?->auto_link_suppressed);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.UNLINK',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9111222333',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Again RDS10713',
            'media_status' => 'none',
        ]);

        $this->assertFalse($service->tryAutoLinkWhatsAppFromMessage($message));
        $this->assertNull($contact->fresh()->linked_order_id);
    }

    public function test_linked_whatsapp_contact_is_not_overwritten_by_different_order_mention(): void
    {
        Order::factory()->create(['order_id' => 'RDS10713', 'customer_phone' => '8888777766']);
        Order::factory()->create(['order_id' => 'RDS99999', 'customer_phone' => '8111111111']);

        $waId = '919444555666';
        $service = app(SecondaryContactLinkService::class);
        $service->linkWhatsAppContact($waId, 'RDS10713', null);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OTHER',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9444555666',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Also asking about RDS99999',
            'media_status' => 'none',
        ]);

        $this->assertFalse($service->tryAutoLinkWhatsAppFromMessage($message));
        $this->assertSame('RDS10713', WhatsAppCloudContact::query()->where('wa_id', $waId)->value('linked_order_id'));
    }

    public function test_link_icon_renders_before_customer_360_in_whatsapp_header(): void
    {
        $blade = file_get_contents(resource_path('views/whatsapp-cloud/partials/thread-pane.blade.php'));

        $unlinkMarker = strpos($blade, 'data-wa-secondary-unlink');
        $vcardMarker = strpos($blade, 'id="waOpenCustomer360"');

        $this->assertNotFalse($unlinkMarker);
        $this->assertNotFalse($vcardMarker);
        $this->assertLessThan($vcardMarker, $unlinkMarker);
    }

    public function test_link_icon_renders_before_customer_360_in_email_header(): void
    {
        $blade = file_get_contents(resource_path('views/email-inbox/partials/thread-pane.blade.php'));

        $unlinkMarker = strpos($blade, 'data-email-secondary-unlink');
        $vcardMarker = strpos($blade, 'id="emailOpenCustomer360"');

        $this->assertNotFalse($unlinkMarker);
        $this->assertNotFalse($vcardMarker);
        $this->assertLessThan($vcardMarker, $unlinkMarker);
    }

    private function createEmailMessage(string $threadId, string $fromEmail, string $subject): IncomingEmailMessage
    {
        return IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'channel' => 'gmail',
            'provider' => 'gmail',
            'provider_message_id' => 'prov-'.$threadId,
            'thread_id' => $threadId,
            'from_email' => $fromEmail,
            'to_emails' => ['support@radiumbox.com'],
            'subject' => $subject,
            'preview' => $subject,
            'received_at' => now(),
            'attachment_count' => 0,
            'status' => IncomingEmailMessageStatus::Received,
        ]);
    }
}