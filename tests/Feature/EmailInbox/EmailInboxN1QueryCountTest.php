<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IntakeChannel;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Models\ZeptomailOutboundEmail;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmailInboxN1QueryCountTest extends TestCase
{
    use RefreshDatabase;

    private const MAX_LIST_THREADS_QUERIES = 20;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.inbox.not_before' => '2026-12-11 00:00:00',
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_thread_list_build_uses_bounded_queries_with_many_threads(): void
    {
        $creator = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            $email = "customer{$i}@example.com";
            $order = Order::query()->create([
                'order_id' => 'RD-C'.$i,
                'serial_number' => 'SN-C'.$i,
                'product_name' => 'MFS 110',
                'device_model' => 'MFS 110',
                'customer_name' => 'Customer '.$i,
                'customer_email' => $email,
                'customer_phone' => '9876500'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'status' => 'active',
                'created_by' => $creator->id,
            ]);

            IncomingEmailMessage::query()->create([
                'intake_channel' => IntakeChannel::Email,
                'mailbox' => 'support@radiumbox.com',
                'provider' => 'fixture',
                'provider_message_id' => 'cust-'.$i,
                'thread_id' => 'thr-customer-'.$i,
                'from_email' => $email,
                'subject' => 'Customer '.$i,
                'preview' => 'Preview',
                'received_at' => '2026-12-11 10:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
                'status' => IncomingEmailMessageStatus::NeedsReview,
                'labels' => [],
                'headers' => [],
                'order_id' => $order->id,
            ]);

            OutgoingEmailMessage::query()->create([
                'thread_id' => 'thr-customer-'.$i,
                'to_email' => $email,
                'subject' => 'Re: Customer '.$i,
                'body_text' => 'Replied',
                'mailbox' => 'support@radiumbox.com',
                'sent_at' => '2026-12-11 11:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
            ]);
        }

        for ($i = 0; $i < 8; $i++) {
            IncomingEmailMessage::query()->create([
                'intake_channel' => IntakeChannel::Email,
                'mailbox' => 'support@radiumbox.com',
                'provider' => 'fixture',
                'provider_message_id' => 'other-'.$i,
                'thread_id' => 'thr-other-'.$i,
                'from_email' => "other{$i}@unknown.example",
                'subject' => 'Other '.$i,
                'preview' => 'Preview',
                'received_at' => '2026-12-11 09:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
                'status' => IncomingEmailMessageStatus::NeedsReview,
                'labels' => [],
                'headers' => [],
            ]);
        }

        for ($i = 0; $i < 5; $i++) {
            IncomingEmailMessage::query()->create([
                'intake_channel' => IntakeChannel::Email,
                'mailbox' => 'support@radiumbox.com',
                'provider' => 'fixture',
                'provider_message_id' => 'auto-'.$i,
                'thread_id' => 'thr-auto-'.$i,
                'from_email' => 'notify@amazon.com',
                'subject' => 'Auto '.$i,
                'preview' => 'Preview',
                'received_at' => '2026-12-11 08:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
                'status' => IncomingEmailMessageStatus::NeedsReview,
                'labels' => [],
                'headers' => [],
            ]);
        }

        for ($i = 0; $i < 4; $i++) {
            ZeptomailOutboundEmail::query()->create([
                'request_id' => 'zm-n1-'.$i,
                'from_email' => 'mail@radiumbox.com',
                'to_email' => "sent{$i}@example.com",
                'subject' => 'Sent '.$i,
                'event_status' => ZeptomailOutboundEmail::STATUS_SENT,
                'sent_at' => '2026-12-11 12:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
            ]);
        }

        Cache::flush();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $service = app(EmailInboxService::class);
        $result = $service->threads(needsReplyOnly: false, limit: 1);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $indexedThreadCount = array_sum($result['tab_counts']);
        $this->assertGreaterThanOrEqual(27, $indexedThreadCount, 'Expected 27+ threads in cold thread index');
        $this->assertLessThanOrEqual(
            self::MAX_LIST_THREADS_QUERIES,
            $queryCount,
            'Thread index build scaled with thread count (N+1); query count: '.$queryCount,
        );

        $indexVersion = (int) Cache::get('email_inbox:index_version', 1);
        $cachedIndex = Cache::get('email_inbox:thread_index:v'.$indexVersion);
        if (is_array($cachedIndex) && $cachedIndex !== []) {
            $sample = $cachedIndex[0];
            $this->assertArrayHasKey('whatsapp', $sample);
            $this->assertNull($sample['whatsapp']);
            $this->assertArrayHasKey('customer_360_url', $sample);
            $this->assertNull($sample['customer_360_url']);
        }
    }

    public function test_thread_detail_still_loads_whatsapp_and_customer_360_url(): void
    {
        $creator = User::factory()->create();
        $email = 'detail@example.com';
        $order = Order::query()->create([
            'order_id' => 'RD-DETAIL',
            'serial_number' => 'SN-DETAIL',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Detail Buyer',
            'customer_email' => $email,
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC-DETAIL',
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'Detail case',
            'description' => 'Detail.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'detail-msg',
            'thread_id' => 'thr-detail-n1',
            'from_email' => $email,
            'subject' => 'Need help',
            'preview' => 'Preview',
            'received_at' => '2026-12-11 10:00:00',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid-detail-n1',
            'phone_number_id' => '100',
            'wa_id' => '9876543210',
            'customer_phone' => '9876543210',
            'contact_name' => 'Detail Buyer',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hi',
            'media_status' => 'none',
            'delivery_status' => 'delivered',
        ]);

        Cache::flush();

        $service = app(EmailInboxService::class);
        $detail = $service->threadDetail('thr-detail-n1');

        $this->assertNotNull($detail['whatsapp']);
        $this->assertStringContainsString('wa_id=9876543210', (string) $detail['whatsapp']['url']);
        $this->assertSame(
            route('dashboard.service-cases.customer-360', ['incident' => $incident->id]),
            $detail['customer_360_url'],
        );
    }
}