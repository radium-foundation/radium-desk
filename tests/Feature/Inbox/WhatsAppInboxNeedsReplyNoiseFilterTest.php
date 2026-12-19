<?php

namespace Tests\Feature\Inbox;

use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WhatsAppInboxNeedsReplyNoiseFilterTest extends TestCase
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
            'whatsapp_cloud.inbox_not_before' => null,
        ]);
    }

    public function test_closing_ack_after_human_reply_is_excluded_from_needs_reply_and_counts(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', $tz));

        $this->waInbound('wamid.Q', 'Customer question', Carbon::parse('2026-12-12 10:00:00', $tz));
        $this->waOutbound('wamid.A', 'Agent answer', Carbon::parse('2026-12-12 10:30:00', $tz), $agent->id);
        $this->waInbound('wamid.ACK', 'thanks', Carbon::parse('2026-12-12 11:45:00', $tz));

        $service = app(WhatsAppCloudInboxService::class);
        $payload = $service->threads(tab: 'customers', needsReplyOnly: true);
        $this->assertSame(0, (int) $payload['needs_reply_count']);
        $this->assertSame([], collect($payload['threads'])->pluck('wa_id')->all());
        $this->assertSame(0, (int) $service->needsReplyCounts()['total']);

        Carbon::setTestNow();
    }

    public function test_archived_thread_stays_archived_when_only_noise_arrives(): void
    {
        $agent = $this->supportAgent();
        $archiveAt = Carbon::parse('2026-12-12 10:00:00');
        $this->waInbound('wamid.ARCH', 'Help', $archiveAt->copy()->subHour());

        WhatsAppCloudContact::query()->updateOrCreate(
            ['wa_id' => self::WA_ID],
            [
                'customer_phone' => '9876543210',
                'needs_reply_dismissed_at' => $archiveAt,
                'needs_reply_dismissed_by_user_id' => $agent->id,
            ],
        );

        $this->waInbound('wamid.DOT', '.', $archiveAt->copy()->addMinutes(5));
        app(WhatsAppCloudInboxService::class)->assignOnInboundIfUnassigned(
            WhatsAppCloudMessage::query()->where('wamid', 'wamid.DOT')->firstOrFail(),
        );

        $contact = WhatsAppCloudContact::query()->where('wa_id', self::WA_ID)->first();
        $this->assertNotNull($contact?->needs_reply_dismissed_at);
    }

    public function test_inbound_image_with_empty_body_still_needs_reply(): void
    {
        $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', $tz));

        $this->waInbound('wamid.IMG', null, Carbon::parse('2026-12-12 10:00:00', $tz), 'image');

        $service = app(WhatsAppCloudInboxService::class);
        $payload = $service->threads(tab: 'customers', needsReplyOnly: true);
        $this->assertSame(1, (int) $payload['needs_reply_count']);
        $this->assertSame(1, (int) $service->needsReplyCounts()['total']);

        Carbon::setTestNow();
    }

    public function test_quick_replies_config_has_full_en_hi_catalog(): void
    {
        $replies = config('whatsapp_cloud.quick_replies', []);
        $this->assertCount(38, $replies);

        $byShortcut = collect($replies)->keyBy('shortcut');
        foreach (['order', 'driver', 'check', 'close'] as $key) {
            $this->assertTrue($byShortcut->has($key), "Missing backward-compatible key: {$key}");
        }

        $this->assertArrayHasKey('shortcut', $replies[0]);
        $this->assertArrayHasKey('label', $replies[0]);
        $this->assertArrayHasKey('body', $replies[0]);
        $this->assertStringContainsString('radiumbox.com/download', (string) $byShortcut->get('driver')['body']);
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->seedCustomerOrder();

        return $user;
    }

    private function seedCustomerOrder(): void
    {
        Order::query()->firstOrCreate(
            ['customer_phone' => '9876543210'],
            [
                'order_id' => 'RD-WA-NOISE',
                'serial_number' => 'SN-WA-NOISE',
                'product_name' => 'MFS',
                'device_model' => 'MFS',
                'transaction_id' => 'TX-WA-NOISE',
                'customer_name' => 'Cust',
                'customer_email' => 'wa-noise@example.com',
                'status' => 'active',
                'created_by' => User::factory()->create()->id,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
        );
    }

    private function waInbound(string $wamid, ?string $body, Carbon $at, string $messageType = 'text'): WhatsAppCloudMessage
    {
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Customer',
            'direction' => 'inbound',
            'message_type' => $messageType,
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);
        $message->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $message->fresh();
    }

    private function waOutbound(string $wamid, string $body, Carbon $at, int $agentId): WhatsAppCloudMessage
    {
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'is_auto_reply' => false,
            'sent_by_user_id' => $agentId,
        ]);
        $message->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $message->fresh();
    }
}