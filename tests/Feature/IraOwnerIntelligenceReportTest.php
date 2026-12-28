<?php

namespace Tests\Feature;

use App\Data\Operations\IraOperationalSnapshotData;
use App\Data\Operations\IraOwnerReportData;
use App\Enums\AttendanceDayStatus;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IraNotificationStatus;
use App\Enums\IraNotificationType;
use App\Enums\LeaveRequestStatus;
use App\Enums\TeamAvailabilityStatus;
use App\Enums\WaitingReason;
use App\Enums\WorkSessionEndReason;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\LeaveRequest;
use App\Models\Order;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkSession;
use App\Services\IncidentReferenceService;
use App\Services\Operations\EveningBriefOrderPrefixBreakdownService;
use App\Services\Operations\IraCommunicationService;
use App\Services\Operations\IraOwnerIntelligenceService;
use App\Services\Operations\IraOwnerReportFormatter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IraOwnerIntelligenceReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'services.telegram.bot_token' => 'test-bot-token',
            'ira.communication.cooldown_minutes' => 60,
        ]);

        $this->enableTelegramNotifications();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_morning_report_sends_only_to_superadmin(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 501],
            ], 200),
        ]);

        $owner = $this->createOwnerWithTelegram('900001', 'Ravi Owner');
        $admin = $this->createAdminWithTelegram('900002');
        $opsAdmin = $this->createOpsAdminWithTelegram('900003');
        $agent = $this->createSupportAgentWithTelegram('900004');

        $this->artisan('ira:send-owner-intelligence --period=morning')->assertSuccessful();

        $this->assertDatabaseHas('ira_notifications', [
            'user_id' => $owner->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
            'status' => IraNotificationStatus::Sent->value,
        ]);

        $this->assertDatabaseMissing('ira_notifications', [
            'user_id' => $admin->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);
        $this->assertDatabaseMissing('ira_notifications', [
            'user_id' => $opsAdmin->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);
        $this->assertDatabaseMissing('ira_notifications', [
            'user_id' => $agent->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);
    }

    public function test_evening_report_sends_only_to_superadmin(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 20:00:00', 'Asia/Kolkata'));

        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 502],
            ], 200),
        ]);

        $owner = $this->createOwnerWithTelegram('910001', 'Ravi Owner');

        $this->artisan('ira:send-owner-intelligence --period=evening')->assertSuccessful();

        $this->assertDatabaseHas('ira_notifications', [
            'user_id' => $owner->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
            'status' => IraNotificationStatus::Sent->value,
        ]);
    }

    public function test_admin_does_not_receive_owner_reports(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 503],
            ], 200),
        ]);

        $owner = $this->createOwnerWithTelegram('920001');
        $admin = $this->createAdminWithTelegram('920002');
        $opsAdmin = $this->createOpsAdminWithTelegram('920003');

        $recipients = app(IraCommunicationService::class)->ownerIntelligenceRecipients();

        $this->assertCount(1, $recipients);
        $this->assertSame($owner->id, $recipients[0]->id);

        $this->artisan('ira:send-owner-intelligence --period=morning')->assertSuccessful();

        $this->assertDatabaseHas('ira_notifications', [
            'user_id' => $owner->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);

        $this->assertDatabaseMissing('ira_notifications', [
            'user_id' => $admin->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);

        $this->assertDatabaseMissing('ira_notifications', [
            'user_id' => $opsAdmin->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);
    }

    public function test_present_and_absent_data_included_in_morning_report(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        $presentAgent = User::factory()->create([
            'name' => 'Present Agent',
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
        ]);
        $presentAgent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $report = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $messages = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');

        $combined = implode("\n", $messages);

        $this->assertStringContainsString('Morning Brief ·', $combined);
        $this->assertStringContainsString('Present', $combined);
        $this->assertStringContainsString('Absent', $combined);
        $this->assertStringContainsString('<pre>', $combined);
    }

    public function test_leave_data_included_in_report(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create([
            'name' => 'Leave Agent',
            'is_active' => true,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        LeaveRequest::query()->create([
            'user_id' => $agent->id,
            'start_date' => '2026-07-10',
            'end_date' => '2026-07-10',
            'reason' => 'Personal leave',
            'status' => LeaveRequestStatus::Approved,
        ]);

        LeaveRequest::query()->create([
            'user_id' => $agent->id,
            'start_date' => '2026-07-15',
            'end_date' => '2026-07-16',
            'reason' => 'Pending approval',
            'status' => LeaveRequestStatus::Pending,
        ]);

        $report = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $messages = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');
        $combined = implode("\n", $messages);

        $this->assertStringContainsString('On leave', $combined);
        $this->assertStringContainsString('Pending leave', $combined);
        $this->assertStringContainsString('L: Leave', $combined);
        $this->assertPreBlockLinesWithinWidth($combined);
    }

    public function test_sla_risk_included_in_report(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        $this->createIncidentFor($agent, 'RD-OWNER-SLA');

        $report = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $messages = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');
        $combined = implode("\n", $messages);

        $this->assertStringContainsString('SLA', $combined);
        $this->assertStringContainsString('Open', $combined);
        $this->assertPreBlockLinesWithinWidth($combined);
    }

    public function test_empty_day_does_not_fail(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 504],
            ], 200),
        ]);

        $owner = $this->createOwnerWithTelegram('930001');

        $this->artisan('ira:send-owner-intelligence --period=morning')->assertSuccessful();
        $this->artisan('ira:send-owner-intelligence --period=evening')->assertSuccessful();

        $morningReport = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $eveningReport = app(IraOwnerIntelligenceService::class)->buildEveningReport();

        $this->assertSame('morning', $morningReport->period);
        $this->assertSame('evening', $eveningReport->period);

        $this->assertDatabaseHas('ira_notifications', [
            'user_id' => $owner->id,
            'notification_type' => IraNotificationType::OwnerIntelligenceReport->value,
        ]);
    }

    public function test_telegram_length_is_safe(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 10:00:00', 'Asia/Kolkata'));

        $report = new IraOwnerReportData(
            date: '2026-07-10',
            period: 'morning',
            team: [
                'present' => array_map(fn (int $index): string => "Present Member {$index}", range(1, 20)),
                'absent' => array_map(fn (int $index): string => "Absent Member {$index}", range(1, 20)),
                'on_leave' => array_map(fn (int $index): string => "Leave Member {$index}", range(1, 20)),
                'late_arrivals' => array_map(fn (int $index): string => "Late Member {$index}", range(1, 20)),
                'pending_leave_approvals' => 12,
                'pending_leave_requesters' => ['A', 'B', 'C'],
            ],
            operations: [
                'open_cases' => 45,
                'sla_overdue' => 12,
                'sla_warning' => 8,
                'overdue_cases' => 12,
                'escalations_pending' => 3,
                'unassigned_important' => 5,
                'waiting_customers' => 20,
                'cases_created' => 0,
                'cases_closed' => 0,
                'escalated_today' => 0,
            ],
            previousDay: [
                'unresolved_carry_forward' => 10,
                'critical_events' => array_map(
                    fn (int $index): string => "Critical operational event {$index}: extended detail about customer impact, SLA breach risk, and required owner attention today.",
                    range(1, 15),
                ),
            ],
            attendance: [
                'on_time_logins' => 0,
                'late_logins' => 0,
                'manual_logouts' => 0,
                'timeout_events' => 0,
                'extra_working_members' => [],
                'away_timeout_members' => [],
            ],
            people: [
                'highlights' => [],
                'bottlenecks' => [],
            ],
            snapshot: new IraOperationalSnapshotData(
                date: '2026-07-10',
                operations: ['open_cases' => 45, 'overdue' => 12, 'warning' => 8],
                team: ['available' => 5, 'leave' => 2],
                performance: ['completed_cases' => 0],
            ),
        );

        $parts = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');

        $this->assertNotEmpty($parts);
        $this->assertSame(1, count($parts));
        $this->assertLessThanOrEqual(IraOwnerReportFormatter::TELEGRAM_MAX_LENGTH, strlen($parts[0]));
        $this->assertSame(3800, IraOwnerReportFormatter::TELEGRAM_MAX_LENGTH);
    }

    public function test_evening_report_is_one_message_and_still_splits_above_the_limit(): void
    {
        $report = new IraOwnerReportData(
            date: '2026-07-10',
            period: 'evening',
            team: [
                'present' => ['Ada', 'Bea', 'Cara'],
                'absent' => [],
                'on_leave' => [],
                'late_arrivals' => [],
                'pending_leave_approvals' => 0,
                'pending_leave_requesters' => [],
            ],
            operations: [
                'open_cases' => 12,
                'sla_overdue' => 2,
                'sla_warning' => 1,
                'overdue_cases' => 2,
                'escalations_pending' => 0,
                'unassigned_important' => 0,
                'waiting_customers' => 0,
                'cases_created' => 4,
                'cases_closed' => 3,
                'escalated_today' => 0,
                'refunds_pending_approval' => 0,
                'refunds_pending_execution' => 0,
                'refunds_submitted_today' => 0,
            ],
            previousDay: [
                'unresolved_carry_forward' => 0,
                'critical_events' => [],
            ],
            attendance: [
                'on_time_logins' => 7,
                'late_logins' => 5,
                'manual_logouts' => 1,
                'timeout_events' => 0,
                'extra_working_members' => [
                    ['name' => 'Shubhanshi Patel', 'overtime_label' => '+40m'],
                    ['name' => 'Avinash Kumar', 'overtime_label' => '+8m'],
                ],
                'away_timeout_members' => [],
            ],
            people: [
                'highlights' => [],
                'bottlenecks' => [],
            ],
            snapshot: new IraOperationalSnapshotData(
                date: '2026-07-10',
                operations: ['open_cases' => 12],
                team: ['available' => 0, 'leave' => 0],
                performance: ['completed_cases' => 0],
            ),
            systemHealth: [
                'uptime_percent' => 100,
                'downtime_incidents' => 0,
                'webhook_health' => [],
                'queue_health' => [
                    'status' => 'Healthy',
                    'actionable_failed' => 0,
                    'archived_dead_letter' => 74,
                    'window_hours' => 48,
                ],
                'automation_executions' => ['total' => 1, 'success' => 1, 'failed' => 0],
                'cashfree_reconciliation' => [
                    'successful_payments' => 4,
                    'desk_orders' => 4,
                    'missing_orders' => 0,
                ],
                'bonvoice_calls' => ['total' => 10, 'inbound' => 6, 'missed' => 1],
                'whatsapp_delivery' => ['sent' => 2, 'delivered' => 2, 'failed' => 0],
                'radiumbox' => [
                    'failed_syncs' => 0,
                    'historical_failed_syncs' => 27,
                    'success_rate_24h' => 100,
                ],
            ],
        );

        $parts = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');
        $body = implode("\n", $parts);

        $this->assertCount(1, $parts);
        $this->assertLessThanOrEqual(3800, strlen($parts[0]));
        $this->assertStringContainsString('Evening Brief ·', $body);
        $this->assertStringContainsString('Team (On/Late)', $body);
        $this->assertMatchesRegularExpression('/Queue\s+H/', $body);
        $this->assertStringContainsString('4p / 0miss', $body);
        $this->assertStringContainsString('Extra', $body);
        $this->assertStringContainsString('Shubhanshi', $body);
        $this->assertStringContainsString('+40m', $body);
        $this->assertStringContainsString('Avinash', $body);
        $this->assertStringContainsString('+8m', $body);
        $this->assertStringContainsString('Order Sync', $body);
        $this->assertStringContainsString('100%', $body);
        $this->assertStringContainsString('TEAM', $body);
        $this->assertStringContainsString('WhatsApp', $body);
        $this->assertPreBlockLinesWithinWidth($body);

        $hugeTeam = $report->team;
        $hugeTeam['on_leave'] = array_map(
            fn (int $index): string => str_repeat('L', 48).$index,
            range(1, 150),
        );
        $overflow = new IraOwnerReportData(
            date: $report->date,
            period: 'evening',
            team: $hugeTeam,
            operations: $report->operations,
            previousDay: $report->previousDay,
            attendance: $report->attendance,
            people: $report->people,
            snapshot: $report->snapshot,
            systemHealth: $report->systemHealth,
        );

        $split = app(IraOwnerReportFormatter::class)->formatTelegramMessages($overflow, 'Ravi');
        $this->assertGreaterThan(1, count($split));
        foreach ($split as $part) {
            $this->assertLessThanOrEqual(IraOwnerReportFormatter::TELEGRAM_MAX_LENGTH, strlen($part));
        }
    }

    public function test_sunday_duty_work_session_counts_as_present_and_working_footer(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create([
            'name' => 'Jyotsana Sunday',
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $agent->id,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:00:00',
            'short_break_count' => 2,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-21',
            'login_at' => Carbon::parse('2026-12-21 09:10:00', 'Asia/Kolkata'),
            'on_time_login' => true,
            'expected_working_minutes' => 490,
        ]);

        $onLeave = User::factory()->create([
            'name' => 'Gaurav Leave',
            'is_active' => true,
        ]);
        $onLeave->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        LeaveRequest::query()->create([
            'user_id' => $onLeave->id,
            'start_date' => '2026-12-19',
            'end_date' => '2026-12-21',
            'reason' => 'Sunday sandwich leave',
            'status' => LeaveRequestStatus::Approved,
        ]);

        $report = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $messages = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');
        $combined = implode("\n", $messages);

        $this->assertContains('Jyotsana Sunday', $report->team['present']);
        $this->assertNotContains('Gaurav Leave', $report->team['present']);
        $this->assertContains('Gaurav Leave', $report->team['on_leave']);
        $this->assertStringContainsString('W: Jyotsana', $combined);
        $this->assertPreBlockLinesWithinWidth($combined);
    }

    public function test_morning_and_evening_brief_headers_and_pre_rows_fit_mobile_telegram_width(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Kolkata'));

        $morning = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $evening = app(IraOwnerIntelligenceService::class)->buildEveningReport();
        $morningBody = implode("\n", app(IraOwnerReportFormatter::class)->formatTelegramMessages($morning, 'Ravi'));
        $eveningBody = implode("\n", app(IraOwnerReportFormatter::class)->formatTelegramMessages($evening, 'Ravi'));

        $this->assertStringContainsString('Morning Brief · 20 Dec', $morningBody);
        $this->assertStringNotContainsString('08:00 IST', $morningBody);
        $this->assertStringContainsString('Evening Brief · 20 Dec', $eveningBody);
        $this->assertStringNotContainsString('20:00 IST', $eveningBody);
        $this->assertStringNotContainsString('YESTERDAY', $morningBody);
        $this->assertStringContainsString('OPS &amp; ORDERS', $morningBody);
        $this->assertStringContainsString('CF', $morningBody);
        $this->assertStringContainsString('Refunds (A/E)', $morningBody);
        $this->assertStringContainsString('TODAY&#039;S OPS', $eveningBody);
        $this->assertStringContainsString('Cases (N/C)', $eveningBody);
        $this->assertStringNotContainsString('AWOC (Today)', $eveningBody);
        $this->assertPreBlockLinesWithinWidth($morningBody);
        $this->assertPreBlockLinesWithinWidth($eveningBody);
    }

    public function test_evening_present_today_uses_logins_when_nobody_is_online(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 20:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create([
            'name' => 'Logged Today',
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Offline,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $agent->id,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:00:00',
            'short_break_count' => 2,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-07-10',
            'login_at' => Carbon::parse('2026-07-10 09:05:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-07-10 18:00:00', 'Asia/Kolkata'),
            'ended_reason' => WorkSessionEndReason::ManualLogout,
            'on_time_login' => true,
            'expected_working_minutes' => 490,
        ]);

        $morning = app(IraOwnerIntelligenceService::class)->buildMorningReport();
        $evening = app(IraOwnerIntelligenceService::class)->buildEveningReport();
        $messages = app(IraOwnerReportFormatter::class)->formatTelegramMessages($evening, 'Ravi');

        $this->assertContains('Logged Today', $morning->team['present']);
        $this->assertContains('Logged Today', $evening->team['present']);
        $this->assertCount(1, $messages);
        $this->assertLessThanOrEqual(3800, strlen($messages[0]));
        $this->assertStringContainsString('Team (On/Late)', $messages[0]);
        $this->assertPreBlockLinesWithinWidth($messages[0]);
        $this->assertContains('Logged Today', $evening->team['present']);
    }

    public function test_evening_brief_order_prefix_breakdown_uses_longest_prefix_and_fits_pre_width(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 20:00:00', 'Asia/Kolkata'));

        $creator = User::factory()->create(['is_active' => true]);
        $creator->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $createdAt = Carbon::parse('2026-12-20 11:30:00', 'Asia/Kolkata');
        foreach (['RBP1001', 'RBP1002', 'RB2001', 'RB2002', 'RB2003', 'RDP3001', 'RDS4001', 'RN5001', 'RNP6001', 'RNP6002', 'RD7001', 'AW-8001'] as $orderId) {
            Order::query()->create([
                'order_id' => $orderId,
                'serial_number' => 'SN-'.$orderId,
                'product_name' => 'MFS 110 E3',
                'device_model' => 'MFS 110 E3',
                'transaction_id' => null,
                'customer_name' => 'Prefix Breakdown Customer',
                'customer_email' => 'prefix-breakdown@example.com',
                'customer_phone' => '9876500000',
                'status' => 'active',
                'created_by' => $creator->id,
                'updated_by' => $creator->id,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $breakdown = app(EveningBriefOrderPrefixBreakdownService::class)->breakdownForReportDate(
            Carbon::parse('2026-12-20', 'Asia/Kolkata')->startOfDay(),
        );

        $this->assertSame(12, $breakdown['to']);
        $this->assertSame(2, $breakdown['rbp']);
        $this->assertSame(3, $breakdown['rb']);
        $this->assertSame(1, $breakdown['rdp']);
        $this->assertSame(1, $breakdown['rds']);
        $this->assertSame(1, $breakdown['rn']);
        $this->assertSame(2, $breakdown['rnp']);
        $this->assertSame(2, $breakdown['other']);

        $this->assertSame('RBP', EveningBriefOrderPrefixBreakdownService::classifyPrefix('RBP12'));
        $this->assertSame('RB', EveningBriefOrderPrefixBreakdownService::classifyPrefix('RB12'));
        $this->assertSame('RNP', EveningBriefOrderPrefixBreakdownService::classifyPrefix('RNP30'));
        $this->assertSame('RN', EveningBriefOrderPrefixBreakdownService::classifyPrefix('RN30'));
        $this->assertNotSame('RB', EveningBriefOrderPrefixBreakdownService::classifyPrefix('RBP1'));
        $this->assertNotSame('RN', EveningBriefOrderPrefixBreakdownService::classifyPrefix('RNP1'));

        $sum = $breakdown['rbp'] + $breakdown['rb'] + $breakdown['rdp'] + $breakdown['rds']
            + $breakdown['rn'] + $breakdown['rnp'] + $breakdown['other'];
        $this->assertSame($breakdown['to'], $sum);

        $report = app(IraOwnerIntelligenceService::class)->buildEveningReport();
        $messages = app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi');
        $combined = implode("\n", $messages);

        $this->assertStringContainsString('ORDERS (TODAY)', $combined);
        $this->assertStringContainsString('Total', $combined);
        $this->assertStringContainsString('RBP', $combined);
        $this->assertStringContainsString('Others', $combined);
        $this->assertStringNotContainsString('TO ', $combined);
        $rdsPos = strpos($combined, 'RDS');
        $rbpPos = strpos($combined, 'RBP');
        $othersPos = strpos($combined, 'Others');
        $totalPos = strpos($combined, 'Total');
        $this->assertNotFalse($rdsPos);
        $this->assertNotFalse($rbpPos);
        $this->assertNotFalse($othersPos);
        $this->assertNotFalse($totalPos);
        $this->assertLessThan($rbpPos, $rdsPos);
        $this->assertLessThan($othersPos, $rbpPos);
        $this->assertLessThan($totalPos, $othersPos);
        $this->assertPreBlockLinesWithinWidth($combined);
    }

    public function test_evening_brief_awo_counts_at_200002_ist_use_full_daily_window(): void
    {
        $creator = User::factory()->create(['is_active' => true]);
        $creator->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        foreach ([
            ['RD-AW-EV-1', 'AW-20-12-26-11', '2026-12-20 21:00:00'],
            ['RD-AW-EV-2', 'AW-20-12-26-12', '2026-12-20 22:00:00'],
            ['RD-AW-EV-OUT', 'AW-19-12-26-01', '2026-12-19 21:00:00'],
        ] as [$orderId, $txn, $createdAtIst]) {
            $order = new Order([
                'order_id' => $orderId,
                'serial_number' => 'SN-'.$orderId,
                'product_name' => 'Device',
                'device_model' => 'Model',
                'transaction_id' => $txn,
                'status' => 'active',
                'created_by' => $creator->id,
            ]);
            $order->created_at = Carbon::parse($createdAtIst, 'Asia/Kolkata');
            $order->save();
        }

        Carbon::setTestNow(Carbon::parse('2026-12-21 20:00:02', 'Asia/Kolkata'));
        $evening = app(IraOwnerIntelligenceService::class)->buildEveningReport();

        $this->assertSame(2, $evening->operations['awo_count']);
    }

    public function test_morning_and_evening_awo_counts_use_report_to_report_window(): void
    {
        $creator = User::factory()->create(['is_active' => true]);
        $creator->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        foreach ([
            ['RD-AW-IN-1', 'AW-20-12-26-01', '2026-12-20 21:00:00'],
            ['RD-AW-IN-2', 'AW-20-12-26-02', '2026-12-20 22:00:00'],
            ['RD-AW-OUT', 'AW-20-12-26-03', '2026-12-20 19:30:00'],
        ] as [$orderId, $txn, $createdAtIst]) {
            $order = new Order([
                'order_id' => $orderId,
                'serial_number' => 'SN-'.$orderId,
                'product_name' => 'Device',
                'device_model' => 'Model',
                'transaction_id' => $txn,
                'status' => 'active',
                'created_by' => $creator->id,
            ]);
            $order->created_at = Carbon::parse($createdAtIst, 'Asia/Kolkata');
            $order->save();
        }

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:15:00', 'Asia/Kolkata'));
        $morning = app(IraOwnerIntelligenceService::class)->buildMorningReport();

        Carbon::setTestNow(Carbon::parse('2026-12-21 20:00:00', 'Asia/Kolkata'));
        $evening = app(IraOwnerIntelligenceService::class)->buildEveningReport();

        $this->assertSame(2, $morning->operations['awo_count']);
        $this->assertSame(2, $evening->operations['awo_count']);
        $this->assertGreaterThanOrEqual(
            $evening->operations['awo_count'],
            $morning->operations['awo_count'],
        );
    }

    public function test_evening_extra_lists_only_active_seconds_beyond_expected_shift(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 20:00:00', 'Asia/Kolkata'));

        foreach (['False Extra', 'True Extra'] as $name) {
            $agent = User::factory()->create([
                'name' => $name,
                'is_active' => true,
                'availability_status' => TeamAvailabilityStatus::Offline,
            ]);
            $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
            TeamMemberWorkSchedule::query()->create([
                'user_id' => $agent->id,
                'work_start_time' => '09:00:00',
                'work_end_time' => '18:00:00',
                'lunch_start_time' => '13:30:00',
                'lunch_end_time' => '14:00:00',
                'short_break_count' => 2,
                'short_break_minutes' => 10,
                'weekly_off_days' => [Carbon::SUNDAY],
            ]);
            WorkSession::query()->create([
                'user_id' => $agent->id,
                'work_date' => '2026-12-21',
                'login_at' => Carbon::parse('2026-12-21 09:00:00', 'Asia/Kolkata'),
                'logout_at' => Carbon::parse('2026-12-21 18:00:00', 'Asia/Kolkata'),
                'ended_reason' => WorkSessionEndReason::ManualLogout,
                'on_time_login' => true,
                'expected_working_minutes' => 490,
                'active_duration_seconds' => $name === 'True Extra' ? 30_000 : 20_000,
                'overtime_seconds' => $name === 'True Extra' ? 600 : 3_600,
            ]);
        }

        $falseExtra = User::query()->where('name', 'False Extra')->firstOrFail();
        $trueExtra = User::query()->where('name', 'True Extra')->firstOrFail();
        $finalizedAt = Carbon::parse('2026-12-21 18:05:00', 'Asia/Kolkata');

        WorkforceAttendanceDay::query()->create([
            'user_id' => $falseExtra->id,
            'work_date' => '2026-12-21',
            'status' => AttendanceDayStatus::Completed,
            'calendar_status' => 'working',
            'is_working_day' => true,
            'is_company_holiday' => false,
            'is_on_leave' => false,
            'has_schedule' => true,
            'session_count' => 1,
            'active_duration_seconds' => 20_000,
            'overtime_seconds' => 3_600,
            'expected_working_minutes' => 490,
            'on_time_login' => true,
            'computed_at' => $finalizedAt,
            'finalized_at' => $finalizedAt,
            'source_version' => 1,
        ]);

        WorkforceAttendanceDay::query()->create([
            'user_id' => $trueExtra->id,
            'work_date' => '2026-12-21',
            'status' => AttendanceDayStatus::Completed,
            'calendar_status' => 'working',
            'is_working_day' => true,
            'is_company_holiday' => false,
            'is_on_leave' => false,
            'has_schedule' => true,
            'session_count' => 1,
            'active_duration_seconds' => 30_000,
            'overtime_seconds' => 600,
            'expected_working_minutes' => 490,
            'on_time_login' => true,
            'computed_at' => $finalizedAt,
            'finalized_at' => $finalizedAt,
            'source_version' => 1,
        ]);

        $report = app(IraOwnerIntelligenceService::class)->buildEveningReport();
        $extraNames = array_column($report->attendance['extra_working_members'], 'name');
        $extraByName = collect($report->attendance['extra_working_members'])->keyBy('name');

        $this->assertNotContains('False Extra', $extraNames);
        $this->assertContains('True Extra', $extraNames);
        $this->assertSame('10m', $extraByName['True Extra']['overtime_label']);
    }

    public function test_open_case_sla_does_not_count_waiting_or_hardware_backlog(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-10 20:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $open = $this->createIncidentFor($agent, 'RD-OWNER-OPEN');
        $waiting = $this->createIncidentFor($agent, 'RD-OWNER-WAITING');
        $hardware = $this->createIncidentFor($agent, 'RDE-OWNER-HARDWARE');

        foreach ([$open, $waiting, $hardware] as $incident) {
            $incident->forceFill([
                'created_at' => Carbon::parse('2026-07-01 09:00:00', 'Asia/Kolkata'),
            ])->save();
        }

        IncidentWaitingState::query()->create([
            'incident_id' => $waiting->id,
            'waiting_reason' => WaitingReason::SerialNumber,
            'started_at' => Carbon::parse('2026-07-02 09:00:00', 'Asia/Kolkata'),
            'sla_paused' => false,
            'created_by' => $agent->id,
        ]);

        $report = app(IraOwnerIntelligenceService::class)->buildEveningReport();

        $this->assertSame(1, $report->operations['open_cases']);
        $this->assertSame(1, $report->operations['sla_overdue']);
        $this->assertSame(1, $report->operations['overdue_cases']);
        $this->assertLessThanOrEqual($report->operations['open_cases'], $report->operations['sla_overdue']);
        $this->assertLessThanOrEqual($report->operations['open_cases'], $report->operations['overdue_cases']);
        $this->assertLessThanOrEqual(
            $report->operations['open_cases'] - $report->operations['sla_overdue'],
            $report->operations['sla_warning'],
        );
    }

    private function assertPreBlockLinesWithinWidth(string $message, int $maxWidth = 27): void
    {
        preg_match_all('/<pre>\s*(.*?)\s*<\/pre>/s', $message, $matches);
        $this->assertNotEmpty($matches[1], 'Expected at least one <pre> block in the message.');

        foreach ($matches[1] as $preContent) {
            foreach (preg_split("/\r\n|\n|\r/", trim($preContent)) ?: [] as $line) {
                if ($line === '') {
                    continue;
                }

                $decoded = html_entity_decode($line, ENT_QUOTES, 'UTF-8');
                $this->assertLessThanOrEqual(
                    $maxWidth,
                    mb_strlen($decoded),
                    'Pre block line exceeded mobile Telegram width: '.$decoded,
                );
            }
        }
    }

    private function createOwnerWithTelegram(string $chatId, string $name = 'Owner User'): User
    {
        $owner = User::factory()->create([
            'name' => $name,
            'first_name' => explode(' ', $name)[0],
            'last_name' => explode(' ', $name)[1] ?? '',
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $owner->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $owner;
    }

    private function createAdminWithTelegram(string $chatId): User
    {
        $admin = User::factory()->create([
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $admin;
    }

    private function createOpsAdminWithTelegram(string $chatId): User
    {
        $opsAdmin = User::factory()->create([
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $opsAdmin->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $opsAdmin;
    }

    private function createSupportAgentWithTelegram(string $chatId): User
    {
        $agent = User::factory()->create([
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        return $agent;
    }

    private function createIncidentFor(User $agent, string $orderId): Incident
    {
        $creator = User::factory()->create();
        $creator->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'MFS 110 E3',
            'device_model' => 'MFS 110 E3',
            'transaction_id' => null,
            'customer_name' => 'Owner Report Customer',
            'customer_email' => 'owner-report@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Internal,
            'title' => 'Owner intelligence case',
            'description' => 'Owner intelligence case.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
            'assigned_to_user_id' => $agent->id,
        ]);
    }
}
