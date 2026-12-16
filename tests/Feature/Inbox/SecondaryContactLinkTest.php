<?php

namespace Tests\Feature\Inbox;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use App\Models\Incident;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

    public function test_rd_order_code_auto_links_when_it_is_unique_and_exists(): void
    {
        Order::factory()->create([
            'order_id' => 'RD120045',
            'customer_phone' => '7000001111',
        ]);

        $message = $this->inboundWhatsApp('919100200300', 'wamid.RD', 'Please check RD120045', '9100200300');

        $this->assertTrue(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($message));
        $this->assertSame('RD120045', WhatsAppCloudContact::query()->where('wa_id', '919100200300')->value('linked_order_id'));
    }

    public function test_alternate_ten_digit_phone_links_latest_order_and_ignores_sender_number(): void
    {
        Order::factory()->create([
            'order_id' => 'RDS50001',
            'customer_phone' => '8888777766',
        ]);
        Order::factory()->create([
            'order_id' => 'RDS50002',
            'customer_phone' => '8888777766',
        ]);

        $message = $this->inboundWhatsApp(
            '919111000222',
            'wamid.PHONE',
            'My number is 9111000222. Customer phone 88887 77766.',
            '9111000222',
        );

        $this->assertTrue(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($message));
        $this->assertSame('RDS50002', WhatsAppCloudContact::query()->where('wa_id', '919111000222')->value('linked_order_id'));
    }

    public function test_unambiguous_serial_links_and_shared_serial_across_customers_does_not(): void
    {
        Order::factory()->create([
            'order_id' => 'RDS61001',
            'customer_phone' => '7000002222',
            'serial_number' => 'B47C11929',
        ]);

        $unique = $this->inboundWhatsApp('919222000333', 'wamid.SERIAL', 'Device serial B47C11929 is dead', '9222000333');
        $this->assertTrue(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($unique));
        $this->assertSame('RDS61001', WhatsAppCloudContact::query()->where('wa_id', '919222000333')->value('linked_order_id'));

        Order::factory()->create([
            'order_id' => 'RDS61002',
            'customer_phone' => '7000003333',
            'serial_number' => 'SHARED99',
        ]);
        Order::factory()->create([
            'order_id' => 'RDS61003',
            'customer_phone' => '7000004444',
            'serial_number' => 'SHARED99',
        ]);

        $ambiguous = $this->inboundWhatsApp('919333000444', 'wamid.SERIAL2', 'Serial SHARED99 please', '9333000444');
        $this->assertFalse(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($ambiguous));
        $this->assertNull(WhatsAppCloudContact::query()->where('wa_id', '919333000444')->value('linked_order_id'));
    }

    public function test_recent_inbound_messages_are_scanned_when_the_current_message_has_no_match(): void
    {
        Order::factory()->create([
            'order_id' => 'RDS44001',
            'customer_phone' => '7000005555',
        ]);
        Order::factory()->create([
            'order_id' => 'RD88001',
            'customer_phone' => '7000006666',
        ]);

        $waId = '919444000555';
        $this->inboundWhatsApp($waId, 'wamid.OLDCODE', 'Earlier I sent RDS44001', '9444000555');
        $current = $this->inboundWhatsApp($waId, 'wamid.NEW', 'ok thanks', '9444000555');

        $this->assertTrue(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($current));
        $this->assertSame('RDS44001', WhatsAppCloudContact::query()->where('wa_id', $waId)->value('linked_order_id'));

        $winnerWa = '919555000666';
        $this->inboundWhatsApp($winnerWa, 'wamid.OLDER', 'RDS44001 from before', '9555000666');
        $winner = $this->inboundWhatsApp($winnerWa, 'wamid.NEWER', 'Use RD88001 now', '9555000666');

        $this->assertTrue(app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($winner));
        $this->assertSame('RD88001', WhatsAppCloudContact::query()->where('wa_id', $winnerWa)->value('linked_order_id'));
    }

    public function test_threads_query_count_stays_bounded_with_many_secondary_links_and_phone_matched_customers(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $linkService = app(SecondaryContactLinkService::class);
        $inbox = app(WhatsAppCloudInboxService::class);

        for ($i = 1; $i <= 12; $i++) {
            $orderCode = sprintf('RDS8%04d', $i);
            Order::factory()->create([
                'order_id' => $orderCode,
                'customer_name' => 'Secondary Customer '.$i,
                'customer_phone' => sprintf('810000%04d', $i),
            ]);

            $waId = '9198000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            $linkService->linkWhatsAppContact($waId, $orderCode, $agent->id);
            $this->inboundWhatsApp($waId, 'wamid.SEC'.$i, 'Ping '.$orderCode, '98000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT));
        }

        for ($i = 1; $i <= 4; $i++) {
            $order = Order::factory()->create([
                'order_id' => sprintf('RDS9%04d', $i),
                'customer_name' => 'Registered Customer '.$i,
                'customer_phone' => sprintf('720000%04d', $i),
            ]);

            Incident::query()->create([
                'order_id' => $order->id,
                'reference_no' => 'SC-SEC-'.$i,
                'category' => 'General',
                'source' => IncidentSource::Call,
                'title' => 'Registered',
                'description' => 'Registered',
                'status' => IncidentStatus::Open,
                'created_by' => $agent->id,
                'updated_by' => $agent->id,
                'assigned_to_user_id' => $agent->id,
            ]);

            $waId = '9197000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            $this->inboundWhatsApp(
                $waId,
                'wamid.REG'.$i,
                'Hello registered '.$i,
                sprintf('720000%04d', $i),
            );
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $payload = $inbox->threads(needsReplyOnly: false);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(65, $queryCount, 'Expected bounded inbox queries, got '.$queryCount);
        $this->assertSame(16, array_sum($payload['tab_counts']));
        $this->assertSame(16, $payload['tab_counts']['customers']);
        $this->assertSame(0, $payload['tab_counts']['unknown']);

        $secondaryWaId = '919800000001';
        $thread = collect($payload['threads'])->firstWhere('wa_id', $secondaryWaId);
        $this->assertIsArray($thread);
        $this->assertSame('Secondary Customer 1', $thread['desk_customer_name']);
        $this->assertSame('RDS80001', $thread['desk_reference']);
        $this->assertSame('customers', $thread['bucket']);
    }

    public function test_backfill_secondary_links_dry_run_does_not_write_and_execute_links_recent_contacts(): void
    {
        Order::factory()->create([
            'order_id' => 'RDS10761',
            'customer_phone' => '7000007777',
        ]);
        Order::factory()->create([
            'order_id' => 'RDS10888',
            'customer_phone' => '7000008888',
        ]);

        $this->inboundWhatsApp('918596912551', 'wamid.CSC', 'sanakerjang csc centre RDS10761', '8596912551');

        WhatsAppCloudContact::query()->create([
            'wa_id' => '919777000888',
            'customer_phone' => '9777000888',
            'is_spam' => false,
            'auto_link_suppressed' => true,
        ]);
        $this->inboundWhatsApp('919777000888', 'wamid.SUP', 'RDS10888', '9777000888');

        $stale = $this->inboundWhatsApp('919666000777', 'wamid.STALE', 'RDS10888', '9666000777');
        $stale->forceFill([
            'created_at' => Carbon::now()->subDays(10),
            'updated_at' => Carbon::now()->subDays(10),
        ])->save();

        $this->artisan('whatsapp-cloud:backfill-secondary-links', [
            '--days' => 7,
            '--dry-run' => true,
        ])->assertSuccessful()
            ->expectsOutputToContain('918596912551 => RDS10761')
            ->expectsOutputToContain('would link 1 of');

        $this->assertNull(WhatsAppCloudContact::query()->where('wa_id', '918596912551')->value('linked_order_id'));

        $this->artisan('whatsapp-cloud:backfill-secondary-links', [
            '--days' => 7,
        ])->assertSuccessful()
            ->expectsOutputToContain('918596912551 => RDS10761')
            ->expectsOutputToContain('Linked 1 of');

        $this->assertSame('RDS10761', WhatsAppCloudContact::query()->where('wa_id', '918596912551')->value('linked_order_id'));
        $this->assertNull(WhatsAppCloudContact::query()->where('wa_id', '919777000888')->value('linked_order_id'));
        $this->assertNull(WhatsAppCloudContact::query()->where('wa_id', '919666000777')->value('linked_order_id'));
    }

    private function inboundWhatsApp(string $waId, string $wamid, string $body, string $customerPhone): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => $customerPhone,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
        ]);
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
