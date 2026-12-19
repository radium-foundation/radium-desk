<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Jobs\SendWhatsAppCloudQaAutoReplyJob;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use App\Services\WhatsAppCloud\WhatsAppCloudWebhookProcessor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppCloudQaAutoReplyTest extends TestCase
{
    use RefreshDatabase;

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

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_feature_flag_off_sends_zero_messages(): void
    {
        Http::fake();
        config(['whatsapp_cloud.qa_auto_reply_enabled' => false]);

        $this->seedApprovedRule();
        $inbound = $this->inboundMessage('driver link please');

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));

        Http::assertNothingSent();
    }

    public function test_unapproved_rule_never_matches_or_sends(): void
    {
        Http::fake();

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-001',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver download'],
            'reply_en' => 'Download at radiumbox.com/download',
            'is_approved' => false,
        ]);

        $inbound = $this->inboundMessage('need driver download link');
        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate($inbound->body);
        $this->assertSame('none', $result['action']);

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
        Http::assertNothingSent();
    }

    public function test_approved_phase_one_rule_matches_non_customer_and_increments_hit_count(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.QA1']]], 200),
        ]);

        $rule = $this->seedApprovedRule();
        $inbound = $this->inboundMessage('please send driver download link');

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.QA1',
            'direction' => 'outbound',
            'is_auto_reply' => 1,
        ]);

        $this->assertSame(1, $rule->fresh()->hit_count);
        $this->assertNotNull($rule->fresh()->last_hit_at);
    }

    public function test_phase_one_ignores_existing_customers(): void
    {
        Http::fake();

        Order::factory()->create(['customer_phone' => '9876543210']);
        $this->seedApprovedRule();
        $inbound = $this->inboundMessage('driver download please');

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
        Http::assertNothingSent();
    }

    public function test_sensitive_keywords_trigger_handoff_once(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.H1']]], 200),
        ]);

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $first = $this->inboundMessage('i need refund for this', 'wamid.IN1');
        $second = $this->inboundMessage('refund status?', 'wamid.IN2');

        $this->assertFalse($service->processInboundMessage($first));
        $this->assertTrue($service->processInboundMessage($second));
        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_order_id_pattern_triggers_handoff_for_non_customer(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.H2']]], 200),
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate('my order RDS11278 status');
        $this->assertSame('handoff', $result['action']);
        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage(
            $this->inboundMessage('my order RDS11278 status'),
        ));
    }

    public function test_media_messages_trigger_handoff(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.H3']]], 200),
        ]);

        $message = $this->inboundMessage('');
        $message->forceFill(['message_type' => 'image'])->save();

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message->fresh()));
        Http::assertSentCount(1);
    }

    public function test_human_agent_reply_within_24h_suppresses_auto_reply(): void
    {
        Http::fake();
        $this->seedApprovedRule();

        $inbound = $this->inboundMessage('driver download');
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.HUMAN',
            'phone_number_id' => '100200300',
            'wa_id' => $inbound->wa_id,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Agent reply',
            'media_status' => 'none',
            'is_auto_reply' => false,
            'created_at' => now()->subHour(),
        ]);

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
        Http::assertNothingSent();
    }

    public function test_max_two_auto_replies_per_24h_enforced(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.A']],
            ], 200),
        ]);

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $waId = '919876543210';

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AR1',
            'phone_number_id' => '100200300',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Auto 1',
            'media_status' => 'none',
            'is_auto_reply' => true,
            'created_at' => now()->subHours(2),
        ]);
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AR2',
            'phone_number_id' => '100200300',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Auto 2',
            'media_status' => 'none',
            'is_auto_reply' => true,
            'created_at' => now()->subHour(),
        ]);

        $this->seedApprovedRule();
        $third = $this->inboundMessage('driver download again', 'wamid.IN3');

        $this->assertFalse($service->processInboundMessage($third));
    }

    public function test_webhook_dispatches_qa_job_when_enabled(): void
    {
        Queue::fake();
        config([
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_min_delay_seconds' => 20,
            'whatsapp_cloud.qa_auto_reply_max_delay_seconds' => 50,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-19 14:00:00'));

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.WEB', '919876543210'));

        Queue::assertPushed(SendWhatsAppCloudQaAutoReplyJob::class, function (SendWhatsAppCloudQaAutoReplyJob $job): bool {
            if ($job->delay === null) {
                return false;
            }

            $delayAt = Carbon::parse($job->delay);
            $seconds = (int) now()->diffInSeconds($delayAt, false);

            return $seconds >= 20 && $seconds <= 50;
        });
    }

    public function test_delayed_qa_job_aborts_when_human_agent_replied_after_inbound(): void
    {
        Http::fake();
        $this->seedApprovedRule();

        $base = Carbon::parse('2026-12-19 15:00:00');
        Carbon::setTestNow($base);

        $inbound = $this->inboundMessage('driver download please', 'wamid.DELAY.HUMAN');
        $inbound->forceFill(['created_at' => $base])->save();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AGENT.BEFORE_JOB',
            'phone_number_id' => '100200300',
            'wa_id' => $inbound->wa_id,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Agent beat Ira',
            'media_status' => 'none',
            'is_auto_reply' => false,
            'created_at' => $base->copy()->addSeconds(25),
        ]);

        Carbon::setTestNow($base->copy()->addSeconds(40));

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound->fresh()));

        Http::assertNothingSent();
    }

    public function test_rapid_three_message_burst_yields_older_jobs_and_sends_one_reply(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.BURST.ONE']]], 200),
        ]);

        $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $base = Carbon::parse('2026-12-19 16:00:00');
        Carbon::setTestNow($base);

        $first = $this->inboundMessage('please', 'wamid.BURST1');
        $first->forceFill(['created_at' => $base, 'body' => 'driver'])->save();
        $second = $this->inboundMessage('send', 'wamid.BURST2');
        $second->forceFill(['created_at' => $base->copy()->addSeconds(4), 'body' => 'driver download'])->save();
        $third = $this->inboundMessage('link', 'wamid.BURST3');
        $third->forceFill(['created_at' => $base->copy()->addSeconds(8), 'body' => 'driver link'])->save();

        Carbon::setTestNow($base->copy()->addSeconds(45));

        $this->assertFalse($service->processInboundMessage($first->fresh()));
        $this->assertFalse($service->processInboundMessage($second->fresh()));
        $this->assertTrue($service->processInboundMessage($third->fresh()));

        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_superadmin_can_manage_and_dry_test_rules(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertOk();

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.store'), [
                'code' => 'QA-TEST',
                'phase' => 'phase_1',
                'segment' => 'non_customer',
                'category' => 'Test',
                'trigger_phrases' => "driver\npricing",
                'reply_en' => 'English reply',
                'reply_hi' => '',
                'after_reply_action' => 'wait_for_customer',
            ])
            ->assertRedirect(route('whatsapp-cloud.auto-replies.index'));

        $rule = WhatsAppAutoReplyRule::query()->where('code', 'QA-TEST')->first();
        $this->assertNotNull($rule);

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.toggle-approval', $rule))
            ->assertRedirect();

        $this->assertTrue($rule->fresh()->is_approved);

        $this->actingAs($superadmin)
            ->postJson(route('whatsapp-cloud.auto-replies.test'), [
                'body' => 'need driver please',
                'segment' => 'non_customer',
                'message_type' => 'text',
                'only_approved' => true,
            ])
            ->assertOk()
            ->assertJsonPath('action', 'reply');
    }

    public function test_non_superadmin_gets_403_on_auto_reply_admin(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertForbidden();
    }

    private function seedApprovedRule(): WhatsAppAutoReplyRule
    {
        return WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-001',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver download', 'driver link'],
            'reply_en' => 'Download RD Service driver: https://radiumbox.com/download',
            'is_approved' => true,
            'approved_at' => now(),
        ]);
    }

    private function inboundMessage(string $body, string $wamid = 'wamid.INBOUND'): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100200300',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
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