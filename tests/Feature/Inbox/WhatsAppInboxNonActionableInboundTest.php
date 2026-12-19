<?php

namespace Tests\Feature\Inbox;

use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxPerformanceService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppInboxNonActionableInboundTest extends TestCase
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

    #[DataProvider('nonActionableInboundTypeProvider')]
    public function test_human_reply_then_non_actionable_inbound_does_not_need_reply_or_sla_dot(
        string $messageType,
    ): void {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', $tz));

        $this->waInbound('wamid.Q', 'Customer question', Carbon::parse('2026-12-12 10:00:00', $tz));
        $this->waOutbound('wamid.A', 'Agent answer', Carbon::parse('2026-12-12 10:30:00', $tz), $agent->id);
        $this->waInbound('wamid.NA', null, Carbon::parse('2026-12-12 11:45:00', $tz), $messageType);

        $payload = app(WhatsAppCloudInboxService::class)->threads(
            tab: 'customers',
            needsReplyOnly: true,
        );

        $this->assertSame(
            [],
            collect($payload['threads'])->filter(fn (array $row): bool => ! empty($row['needs_reply']))->values()->all(),
        );
        $this->assertSame(0, (int) $payload['needs_reply_count']);

        $all = app(WhatsAppCloudInboxService::class)->threads(tab: 'customers', preferredWaId: self::WA_ID);
        $thread = collect($all['threads'])->firstWhere('wa_id', self::WA_ID);
        $this->assertIsArray($thread);
        $this->assertFalse($thread['needs_reply']);
        $this->assertNull($thread['sla_dot_class']);

        Carbon::setTestNow();
    }

    public function test_needs_reply_sidebar_excludes_replied_thread_even_when_preferred_wa_id(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', $tz));

        $this->waInbound('wamid.NEEDS', 'Please help', Carbon::parse('2026-12-12 10:00:00', $tz));
        $this->waOutbound('wamid.REPLY', 'On it', Carbon::parse('2026-12-12 10:05:00', $tz), $agent->id);

        $service = app(WhatsAppCloudInboxService::class);
        $needsReplyPayload = $service->threads(
            tab: 'customers',
            needsReplyOnly: true,
            preferredWaId: self::WA_ID,
        );

        $this->assertSame(
            [],
            collect($needsReplyPayload['threads'])->pluck('wa_id')->all(),
        );
        $this->assertSame(0, (int) $needsReplyPayload['needs_reply_count']);

        $messages = $service->threadMessages(self::WA_ID);
        $this->assertCount(2, $messages['messages'] ?? []);
        $this->assertStringContainsString('On it', collect($messages['messages'])->pluck('body')->implode("\n"));

        $html = (string) $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'needs_reply' => 1,
            'wa_id' => self::WA_ID,
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('No conversations in this tab', $html);
        $this->assertStringContainsString('On it', $html);
        $this->assertSame(0, substr_count($html, 'wa-inbox-thread-item'));

        Carbon::setTestNow();
    }

    public function test_actionable_inbound_after_human_reply_still_needs_reply_and_sla(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', $tz));

        $this->waInbound('wamid.OLD', 'First question', Carbon::parse('2026-12-12 09:00:00', $tz));
        $this->waOutbound('wamid.OLD-OUT', 'First answer', Carbon::parse('2026-12-12 09:30:00', $tz), $agent->id);
        $this->waInbound('wamid.NEW', 'Follow-up question', Carbon::parse('2026-12-12 11:00:00', $tz));

        $payload = app(WhatsAppCloudInboxService::class)->threads(
            tab: 'customers',
            needsReplyOnly: true,
            preferredWaId: self::WA_ID,
        );

        $this->assertCount(1, $payload['threads']);
        $thread = $payload['threads'][0];
        $this->assertTrue($thread['needs_reply']);
        $this->assertNotNull($thread['sla_dot_class']);
        $this->assertStringContainsString('wa-inbox-dot', (string) $thread['sla_dot_class']);

        Carbon::setTestNow();
    }

    public function test_archived_thread_is_not_reopened_by_non_actionable_inbound_in_performance_metrics(): void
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

        $this->waInbound('wamid.UNS', null, $archiveAt->copy()->addMinutes(30), 'unsupported');

        Carbon::setTestNow(Carbon::parse('2026-12-12 18:00:00'));
        $report = app(InboxPerformanceService::class)->buildReport('today', 'whatsapp');
        $row = collect($report['agents'])->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($row);
        $this->assertSame(0, (int) ($row['reopened_count'] ?? -1));

        Carbon::setTestNow();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonActionableInboundTypeProvider(): array
    {
        return [
            'unsupported' => ['unsupported'],
            'reaction' => ['reaction'],
            'system' => ['system'],
            'sticker' => ['sticker'],
        ];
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
                'order_id' => 'RD-WA-NA',
                'serial_number' => 'SN-WA-NA',
                'product_name' => 'MFS',
                'device_model' => 'MFS',
                'transaction_id' => 'TX-WA-NA',
                'customer_name' => 'Cust',
                'customer_email' => 'wa-na@example.com',
                'status' => 'active',
                'created_by' => User::factory()->create()->id,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
        );
    }

    private function waInbound(
        string $wamid,
        ?string $body,
        Carbon $at,
        string $messageType = 'text',
    ): WhatsAppCloudMessage {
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
