<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Console\Commands\SyncWhatsAppQaCtaRulesCommand;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Tests\TestCase;

class WhatsAppInboxP314BatchTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    private const PRIMARY_WA_ID = '919911003347';

    private const SECONDARY_WA_ID = '919911003304';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Cache::flush();

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_supervised_keep_needs_reply' => false,
        ]);
    }

    public function test_self_serve_ira_reply_clears_needs_reply_while_handoff_keeps_it(): void
    {
        $user = $this->agent();
        $this->seedCustomerOrder($user);
        $this->seedInbound(self::WA_ID, 'wamid.IN.SELF', 'What is RD service price?', now()->subMinutes(3));

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT.SELF',
            'phone_number_id' => '555666777',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Self-serve answer',
            'is_auto_reply' => true,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now()->subMinute(),
            'raw_payload' => [
                'qa_auto_reply' => ['action' => 'reply', 'reason' => 'rule_match', 'clears_needs_reply' => true],
            ],
        ]);

        $cleared = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 1]));
        $cleared->assertOk();
        $cleared->assertSee('No conversations in this tab', false);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.HAND',
            'phone_number_id' => '555666777',
            'wa_id' => '919955566677',
            'customer_phone' => '9955566677',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Technical help',
            'media_status' => 'none',
            'created_at' => now()->subMinutes(2),
        ]);
        Order::factory()->create(['customer_phone' => '9955566677']);
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT.HAND',
            'phone_number_id' => '555666777',
            'wa_id' => '919955566677',
            'customer_phone' => '9955566677',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Handoff to support',
            'is_auto_reply' => true,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now()->subMinute(),
            'raw_payload' => [
                'qa_auto_reply' => ['action' => 'handoff', 'reason' => 'technical_error', 'clears_needs_reply' => false],
            ],
        ]);

        $needsHandoff = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 1]));
        $needsHandoff->assertOk();
        $needsHandoff->assertSee('Technical help', false);
    }

    public function test_primary_completion_template_clears_linked_secondary_needs_reply(): void
    {
        $user = $this->agent();
        Order::factory()->create([
            'order_id' => 'RDS24465',
            'customer_phone' => '9911003347',
        ]);
        WhatsAppCloudContact::query()->create([
            'wa_id' => self::SECONDARY_WA_ID,
            'customer_phone' => '9911003304',
            'linked_customer_phone' => '9911003347',
            'linked_order_id' => 'RDS24465',
            'linked_at' => now(),
        ]);

        $inboundAt = now()->subMinutes(30);
        $secondaryInbound = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.SEC',
            'phone_number_id' => '555666777',
            'wa_id' => self::SECONDARY_WA_ID,
            'customer_phone' => '9911003304',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Driver install?',
            'media_status' => 'none',
        ]);
        $secondaryInbound->forceFill([
            'created_at' => $inboundAt,
            'updated_at' => $inboundAt,
        ])->save();

        $primaryTemplateAt = $inboundAt->copy()->addMinutes(5);
        $primaryOutbound = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.TPL.PRIMARY',
            'phone_number_id' => '555666777',
            'wa_id' => self::PRIMARY_WA_ID,
            'customer_phone' => '9911003347',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'driver_installation_guide',
            'media_status' => 'none',
            'delivery_status' => 'delivered',
        ]);
        $primaryOutbound->forceFill([
            'created_at' => $primaryTemplateAt,
            'updated_at' => $primaryTemplateAt,
        ])->save();

        $service = app(\App\Services\WhatsAppCloud\WhatsAppCloudInboxService::class);
        $reflection = new ReflectionClass($service);
        $linkedMethod = $reflection->getMethod('linkedPrimaryCompletionResolvedAtByWaId');
        $linkedMethod->setAccessible(true);
        $lastInboundMap = collect([self::SECONDARY_WA_ID => $inboundAt->toIso8601String()]);
        $resolvedMap = $linkedMethod->invoke($service, [self::SECONDARY_WA_ID], $lastInboundMap);
        $this->assertTrue($resolvedMap->has(self::SECONDARY_WA_ID), 'Expected linked primary completion timestamp for secondary thread.');

        $payload = $service->threads(tab: 'customers', needsReplyOnly: true, viewer: $user);
        $secondaryRow = collect($payload['threads'])->firstWhere('wa_id', self::SECONDARY_WA_ID);
        $this->assertNull($secondaryRow, 'Secondary thread should be cleared from Needs Reply after primary template.');
    }

    public function test_duplicate_agent_reply_posts_only_send_once_within_fifteen_seconds(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT.DEDUPE']]], 200),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.IN.DEDUPE', 'Ping', now()->subMinute());

        $url = route('whatsapp-cloud.threads.reply', self::WA_ID);
        $payload = ['body' => 'Same reply body'];

        $this->actingAs($user)->postJson($url, $payload)->assertOk()->assertJson(['ok' => true]);
        $this->actingAs($user)->postJson($url, $payload)->assertOk()->assertJson(['ok' => true]);

        Http::assertSentCount(1);
        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->where('body', 'Same reply body')->count());
    }

    public function test_vague_duplicate_greeting_collapses_for_auto_reply(): void
    {
        $service = app(WhatsAppCloudQaAutoReplyService::class);
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_1']);
        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-GREET',
            'phase' => 'phase_1',
            'segment' => 'existing_customer',
            'category' => 'Greeting',
            'trigger_phrases' => ['hii'],
            'reply_en' => 'How can I help?',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $result = $service->evaluate('Hii Hii', 'text', 'existing_customer', true, self::WA_ID);
        $this->assertSame('ask_follow_up', $result['action']);
        $this->assertSame('vague_greeting', $result['reason']);
    }

    public function test_five_minute_cooldown_blocks_second_ira_reply(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_1']);
        Order::factory()->create(['customer_phone' => '9876543210']);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT.COOL',
            'phone_number_id' => '555666777',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Earlier Ira reply',
            'is_auto_reply' => true,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now()->subMinutes(2),
            'raw_payload' => [
                'qa_auto_reply' => ['action' => 'reply', 'reason' => 'rule_match', 'clears_needs_reply' => true],
            ],
        ]);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-TRACK',
            'phase' => 'phase_1',
            'segment' => 'existing_customer',
            'category' => 'Track',
            'trigger_phrases' => ['track order'],
            'reply_en' => 'Track at radiumbox.com/track',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        Http::fake();
        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $secondInbound = $this->inbound('wamid.COOL2', 'track order again');
        $this->assertFalse($service->processInboundMessage($secondInbound));
        Http::assertNothingSent();
    }

    public function test_temporary_block_phrase_hands_off_instead_of_l1_sales_link(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);
        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-L1',
            'phase' => 'phase_2',
            'segment' => 'non_customer',
            'category' => 'L1 Device',
            'trigger_phrases' => ['l1 device'],
            'reply_en' => 'Buy a new L1 device at https://radiumbox.com/l1',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate('my l1 device temporary block');
        $this->assertSame('handoff', $result['action']);
        $this->assertSame('technical_error', $result['reason']);
        $this->assertStringNotContainsString('radiumbox.com/l1', (string) ($result['reply'] ?? ''));
    }

    public function test_forgot_transaction_id_reply_starts_with_hi(): void
    {
        $reflection = new ReflectionClass(SyncWhatsAppQaCtaRulesCommand::class);
        $en = (string) $reflection->getConstant('FORGOT_TXN_REPLY_EN');
        $hi = (string) $reflection->getConstant('FORGOT_TXN_REPLY_HI');

        $this->assertStringStartsWith('Hi!', $en);
        $this->assertStringStartsWith('नमस्ते!', $hi);
    }

    public function test_inbox_partial_lists_prominent_active_thread_class(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.UI', 'UI ping', now());

        $html = (string) $this->actingAs($user)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('is-active', $html);
        $this->assertStringContainsString('wa-inbox-thread-item', $html);
    }

    private function agent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function seedCustomerOrder(User $user): void
    {
        Order::query()->create([
            'order_id' => 'RDS-P314',
            'serial_number' => 'SN-P314',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-P314',
            'customer_name' => 'P314 Customer',
            'customer_email' => 'p314@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
    }

    private function seedInbound(string $waId, string $wamid, string $body, Carbon $at): void
    {
        WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '555666777',
            'wa_id' => $waId,
            'customer_phone' => substr($waId, -10),
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'created_at' => $at,
        ]);
    }

    private function inbound(string $wamid, string $body): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '555666777',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'created_at' => now(),
        ]);
    }
}