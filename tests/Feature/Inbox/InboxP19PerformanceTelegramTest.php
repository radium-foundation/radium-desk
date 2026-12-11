<?php

namespace Tests\Feature\Inbox;

use App\Models\EmailInboxThreadState;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Data\TeamActivityCallMetrics;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use App\Enums\OutgoingEmailMessageStatus;
use App\Services\Inbox\InboxPerformanceService;
use App\Services\Inbox\InboxPerformanceTelegramSnapshot;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupContext;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceMessageChunker;
use App\Services\Operations\AgentPerformance\AgentPerformanceReport;
use App\Services\Operations\AgentPerformance\AgentPerformanceStaffRow;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use App\Services\Operations\AgentPerformance\TeamCallChampionRanker;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InboxP19PerformanceTelegramTest extends TestCase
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
            'whatsapp_cloud.phone_number_id' => '555666777',
            'inbound_email.enabled' => true,
            'app.timezone' => 'Asia/Kolkata',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_today_and_yesterday_windows_use_18_30_ist_boundaries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 16:00:00', 'Asia/Kolkata'));
        $service = app(InboxPerformanceService::class);

        $today = $service->buildReport('today', 'whatsapp');
        $this->assertSame('2026-12-02 18:30:00', $today['period_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 16:00:00', $today['period_end']->format('Y-m-d H:i:s'));
        $this->assertFalse($today['period_half_open']);

        $yesterday = $service->buildReport('yesterday', 'whatsapp');
        $this->assertSame('2026-12-01 18:30:00', $yesterday['period_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-02 18:30:00', $yesterday['period_end']->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $window = app(AgentPerformanceWindowResolver::class)->resolve('daily', '2026-12-03');
        $yesterdayAtSnap = $service->buildReport('yesterday', 'whatsapp');
        $this->assertSame($window->startsAt->format('Y-m-d H:i:s'), $yesterdayAtSnap['period_start']->format('Y-m-d H:i:s'));
        $this->assertSame($window->endsAt->format('Y-m-d H:i:s'), $yesterdayAtSnap['period_end']->format('Y-m-d H:i:s'));
    }

    public function test_archive_reopen_tracks_return_median_and_claws_back_archive_sla(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-07-07 12:00:00', $tz));

        $inboundAt = Carbon::parse('2026-07-07 10:50:00', $tz);
        $archiveAt = Carbon::parse('2026-07-07 10:52:00', $tz);
        $returnAt = Carbon::parse('2026-07-07 11:20:00', $tz);

        $this->waMessage('inbound', 'wamid.P19-1', 'Need help', $inboundAt);

        WhatsAppCloudContact::query()->updateOrCreate(
            ['wa_id' => self::WA_ID],
            [
                'customer_phone' => '9876543210',
                'needs_reply_dismissed_at' => $archiveAt,
                'needs_reply_dismissed_by_user_id' => $agent->id,
            ],
        );

        $this->waMessage('inbound', 'wamid.P19-RETURN', 'Still broken', $returnAt);

        $report = app(InboxPerformanceService::class)->buildReport('today', 'whatsapp');
        $row = collect($report['agents'])->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['archived']);
        $this->assertSame(1, (int) $row['reopened_count']);
        $this->assertSame(28, (int) $row['median_reopen_minutes']);
        $this->assertTrue($row['reopen_alert']);
        $this->assertSame(0.0, (float) $row['sla_met_pct']);
    }

    public function test_off_hours_reply_pair_records_zero_working_minutes_and_off_hours_count(): void
    {
        $agent = $this->supportAgent('Night Agent');
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-07-06 23:30:00', $tz));

        $night = Carbon::parse('2026-07-06 22:10:00', $tz);
        $this->waMessage('inbound', 'wamid.P19-NIGHT', 'Emergency', $night);
        $this->waMessage('outbound', 'wamid.P19-NIGHT-OUT', 'On it', $night->copy()->addMinutes(8), false, $agent->id);

        $report = app(InboxPerformanceService::class)->buildReport('today', 'whatsapp');
        $row = collect($report['agents'])->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['off_hours_count']);
        $this->assertSame('0m', $row['median_frt_label']);
        $this->assertSame(100.0, (float) $row['sla_met_pct']);
    }

    public function test_channel_specific_sla_uses_ten_minutes_for_whatsapp_and_thirty_for_email(): void
    {
        $agent = $this->supportAgent('Dual Agent');
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-07-07 15:00:00', $tz));

        $waStart = Carbon::parse('2026-07-07 10:50:00', $tz);
        $this->waMessage('inbound', 'wamid.P19-WA', 'WA question', $waStart);
        $this->waMessage('outbound', 'wamid.P19-WA-OUT', 'WA reply', $waStart->copy()->addMinutes(12), false, $agent->id);

        $threadId = 'thr-p19-mail';
        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'channel' => 'support',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-p19',
            'thread_id' => $threadId,
            'from_email' => 'customer@example.com',
            'from_name' => 'Customer',
            'to_emails' => ['support@radiumbox.com'],
            'subject' => 'Need help',
            'preview' => 'Please assist',
            'received_at' => Carbon::parse('2026-07-07 10:40:00', $tz),
            'attachment_count' => 0,
            'status' => IncomingEmailMessageStatus::Received,
        ]);
        OutgoingEmailMessage::query()->create([
            'mailbox' => 'support@radiumbox.com',
            'to_email' => 'customer@example.com',
            'thread_id' => $threadId,
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-p19-out',
            'status' => OutgoingEmailMessageStatus::Sent,
            'sent_by_user_id' => $agent->id,
            'sent_at' => Carbon::parse('2026-07-07 11:05:00', $tz),
            'subject' => 'Re: Need help',
            'body_html' => '<p>Done</p>',
        ]);

        $report = app(InboxPerformanceService::class)->buildReport('today', 'all');
        $row = collect($report['agents'])->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['whatsapp']['replied']);
        $this->assertSame(1, (int) $row['email']['replied']);
        $this->assertSame(50.0, (float) $row['sla_met_pct']);
    }

    public function test_group_formatter_appends_inbox_section_after_calls_before_legend(): void
    {
        $window = new AgentPerformanceWindow(
            period: 'daily',
            label: 'Daily · 3 Dec 2025',
            startsAt: Carbon::parse('2026-12-02 18:30:00', 'Asia/Kolkata'),
            endsAt: Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
            snapshotAt: Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'),
            windowKey: '2026-12-03',
            sessionsCovered: true,
            sessionsPartial: false,
            attributionsCovered: true,
            attributionsPartial: false,
        );
        $report = new AgentPerformanceReport(
            window: $window,
            staff: [new AgentPerformanceStaffRow(1, 'Kanchan', 3600, 7200, 7200, 1, 0, 0, 0, 0)],
            unassignedMiss: null,
            customerInactive: null,
            totalStaffAutoLogouts: null,
        );

        $snapshot = new InboxPerformanceTelegramSnapshot(
            '💬 Inbox: WA 3m · Mail 19m · SLA 92% · Cleared 12',
            ['• Kanchan: WA 4 (3m) · Mail 2 (19m) · SLA 100% · 🌙 1 · ↩ 1 (28m) · 🔴 2'],
            '⚠️ Pending: 3 red · UA 1',
        );

        $context = new AgentPerformanceGroupContext(
            [],
            [1 => new TeamActivityCallMetrics(3, 3, 0, 90, '90s')],
            false,
            [1],
            $snapshot,
        );

        $text = (new AgentPerformanceGroupFormatter(
            new AgentPerformanceMessageChunker,
            new TeamCallChampionRanker,
        ))->render($report, $context);

        $callsPos = strpos($text, '★ Calls:');
        $inboxPos = strpos($text, '💬 Inbox:');
        $legendPos = strpos($text, 'L Logouts');
        $this->assertNotFalse($callsPos);
        $this->assertNotFalse($inboxPos);
        $this->assertNotFalse($legendPos);
        $this->assertTrue($callsPos < $inboxPos && $inboxPos < $legendPos);
        $this->assertLessThanOrEqual(
            AgentPerformanceMessageChunker::TELEGRAM_LIMIT,
            mb_strlen($text),
        );
    }

    private function supportAgent(string $name = 'Support Agent'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function waMessage(
        string $direction,
        string $wamid,
        string $body,
        Carbon $at,
        bool $autoReply = false,
        ?int $sentByUserId = null,
    ): WhatsAppCloudMessage {
        Order::query()->firstOrCreate(
            ['customer_phone' => '9876543210'],
            [
                'order_id' => 'RD-P19',
                'serial_number' => 'SN-P19',
                'product_name' => 'MFS',
                'device_model' => 'MFS',
                'transaction_id' => 'TX-P19',
                'customer_name' => 'Cust',
                'customer_email' => 'p19@example.com',
                'status' => 'active',
                'created_by' => User::factory()->create()->id,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
        );

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => $direction,
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'is_auto_reply' => $autoReply,
            'sent_by_user_id' => $sentByUserId,
        ]);
        $message->forceFill([
            'created_at' => $at,
            'updated_at' => $at,
        ])->saveQuietly();

        return $message->fresh();
    }
}