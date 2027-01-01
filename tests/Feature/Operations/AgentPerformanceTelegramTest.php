<?php

namespace Tests\Feature\Operations;

use App\Enums\CompanyHolidayType;
use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\ServiceCaseClosureActorClass;
use App\Enums\ServiceCaseClosureSource;
use App\Enums\WorkSessionEndReason;
use App\Enums\WorkSessionOrigin;
use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\BonvoiceCallEvent;
use App\Models\CompanyHoliday;
use App\Models\LeaveRequest;
use App\Models\ServiceCaseClosureAttribution;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionTimeoutEvent;
use App\Services\Dashboard\TeamActivityCallMetricsService;
use App\Services\Operations\AgentPerformance\AgentPerformanceAggregator;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceReport;
use App\Services\Operations\AgentPerformance\AgentPerformanceStaffRow;
use App\Services\Operations\AgentPerformance\AgentPerformanceSuperAdminFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceTelegramService;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Cases\CreatesOpenServiceCase;
use Tests\TestCase;

class AgentPerformanceTelegramTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedDeskRoles();
        config([
            'agent_performance_telegram.enabled' => false,
            'agent_performance_telegram.superadmin_enabled' => false,
            'agent_performance_telegram.group_enabled' => false,
            'agent_performance_telegram.group_daily_enabled' => true,
            'agent_performance_telegram.group_chat_id' => null,
            'services.telegram.bot_token' => 'test-bot-token',
        ]);
        $this->enableTelegramNotifications();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ranking_tie_breakers_follow_active_manual_miss_logout_and_name(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $lowerActive = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Zara');
        $fewerManual = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Amy');
        $moreMiss = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Zoe');
        $moreLogouts = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Yara');
        $laterName = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Xena');
        $earlierName = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Aaron');

        $this->workSession($lowerActive, 100, '10:00:00', '11:00:00');
        foreach ([$fewerManual, $moreMiss, $moreLogouts, $laterName, $earlierName] as $agent) {
            $this->workSession($agent, 200, '10:00:00', '12:00:00');
        }

        $this->manual($fewerManual, 1);
        $this->manual($moreMiss, 3);
        $this->manual($moreLogouts, 3);
        $this->manual($laterName, 3);
        $this->manual($earlierName, 3);

        $this->miss($moreMiss, 2, ServiceCaseAutoCloseRule::Idle7d);
        $this->miss($moreLogouts, 1, ServiceCaseAutoCloseRule::OverdueAppointment3d);
        $this->miss($laterName, 1, ServiceCaseAutoCloseRule::Idle7d);
        $this->miss($earlierName, 1, ServiceCaseAutoCloseRule::OverdueAppointment3d);

        $this->staffTimeout($moreLogouts);
        $this->staffTimeout($moreMiss);

        $names = array_map(
            fn ($row) => $row->name,
            $this->report()->staff,
        );

        $this->assertSame(['Aaron', 'Xena', 'Yara', 'Zoe', 'Amy', 'Zara'], $names);
    }

    public function test_equal_names_rank_by_user_id(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $first = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Same Name');
        $second = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Same Name');
        $this->workSession($first, 100, '10:00:00', '11:00:00');
        $this->workSession($second, 100, '10:00:00', '11:00:00');

        $ids = array_map(fn ($row) => $row->userId, $this->report()->staff);

        $this->assertSame([$first->id, $second->id], $ids);
    }

    public function test_open_session_is_measured_to_1830_and_not_mutated(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Open Agent');
        $session = $this->workSession($agent, 3600, '10:00:00', null, 600);

        $row = $this->report()->staff[0];

        $this->assertSame(3600, $row->activeSeconds);
        $this->assertSame(600, $row->idleSeconds);
        $this->assertSame(8 * 3600 + 30 * 60, $row->onlineSeconds);
        $this->assertNull($session->fresh()->logout_at);
        $this->assertSame(3600, (int) $session->fresh()->active_duration_seconds);
    }

    public function test_crossing_session_and_non_attributable_session_do_not_double_count(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Clip Agent');
        $this->workSession($agent, 4000, '2026-12-02 23:00:00', '2026-12-03 01:00:00', 2000, absolute: true);
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-03',
            'login_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-03 13:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::System,
            'is_attributable' => false,
            'active_duration_seconds' => 99999,
            'idle_duration_seconds' => 99999,
            'ended_reason' => WorkSessionEndReason::SessionReplaced,
        ]);

        $row = $this->report()->staff[0];

        $this->assertSame(4000, $row->activeSeconds);
        $this->assertSame(2000, $row->idleSeconds);
        $this->assertSame(7200, $row->onlineSeconds);
    }

    public function test_timeouts_are_deduplicated_and_superadmin_is_excluded(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Timeout Agent');
        $admin = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Also Super');
        $admin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        $superadmin = $this->staff(RolePermissionSeeder::ROLE_SUPERADMIN, 'Owner');

        $session = $this->workSession($agent, 100, '10:00:00', '11:00:00');
        $session->forceFill([
            'ended_reason' => WorkSessionEndReason::HumanInactivityStaff,
            'logout_at' => Carbon::parse('2026-12-03 11:00:00', 'Asia/Kolkata'),
        ])->save();
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $agent->id,
            'occurred_at' => Carbon::parse('2026-12-03 11:00:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivityStaff,
            'role_snapshot' => 'agent',
            'work_session_id' => $session->id,
        ]);
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $agent->id,
            'occurred_at' => Carbon::parse('2026-12-03 15:00:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivityStaff,
            'role_snapshot' => 'agent',
            'work_session_id' => null,
        ]);
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $agent->id,
            'occurred_at' => Carbon::parse('2026-12-03 16:00:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::AwayTimeout,
            'role_snapshot' => 'agent',
        ]);
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $superadmin->id,
            'occurred_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivitySuperAdmin,
            'role_snapshot' => 'superadmin',
        ]);
        $this->workSession($admin, 5000, '09:00:00', '17:00:00');

        $report = $this->report();
        $names = array_map(fn ($row) => $row->name, $report->staff);

        $this->assertSame(['Timeout Agent'], $names);
        // 11:00 staff timeout, plus the 16:00 away event. The 15:00 orphan
        // human-inactivity row echoes the 11:00 session (no login in between).
        $this->assertSame(2, $report->staff[0]->autoLogouts);
        $this->assertSame(2, $report->totalStaffAutoLogouts);
        $this->assertNotContains('Also Super', $names);
        $this->assertNotContains('Owner', $names);
    }

    public function test_staff_away_timeout_without_an_event_counts_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Away Only');
        $this->endedSession($agent, WorkSessionEndReason::AwayTimeout);

        $this->assertSame(1, $this->report()->staff[0]->autoLogouts);
        $this->assertSame(1, $this->report()->totalStaffAutoLogouts);
    }

    public function test_staff_away_timeout_with_matching_event_counts_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Away Matched');
        $session = $this->endedSession($agent, WorkSessionEndReason::AwayTimeout);
        $this->timeoutEvent($agent, WorkSessionEndReason::AwayTimeout, '11:00:00', $session->id);

        $this->assertSame(1, $this->report()->staff[0]->autoLogouts);
    }

    public function test_staff_human_inactivity_counts_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Inactivity');
        $this->endedSession($agent, WorkSessionEndReason::HumanInactivityStaff);

        $this->assertSame(1, $this->report()->staff[0]->autoLogouts);
    }

    public function test_super_admin_inactivity_reason_is_not_a_staff_auto_logout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Staff Reason');
        $session = $this->endedSession($agent, WorkSessionEndReason::HumanInactivitySuperAdmin);
        $this->timeoutEvent($agent, WorkSessionEndReason::HumanInactivitySuperAdmin, '11:00:00', $session->id);

        $this->assertSame(0, $this->report()->staff[0]->autoLogouts);
        $this->assertSame(0, $this->report()->totalStaffAutoLogouts);
    }

    public function test_manual_logout_is_not_a_staff_auto_logout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Manual');
        $session = $this->endedSession($agent, WorkSessionEndReason::ManualLogout);
        $this->timeoutEvent($agent, WorkSessionEndReason::ManualLogout, '11:00:00', $session->id);

        $this->assertSame(0, $this->report()->staff[0]->autoLogouts);
    }

    public function test_session_replaced_is_not_a_staff_auto_logout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Replaced');
        $session = $this->endedSession($agent, WorkSessionEndReason::SessionReplaced);
        $this->timeoutEvent($agent, WorkSessionEndReason::SessionReplaced, '11:00:00', $session->id);

        $this->assertSame(0, $this->report()->staff[0]->autoLogouts);
    }

    public function test_duplicate_timeout_representations_dedupe_by_work_session_id(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Deduped');
        $session = $this->endedSession($agent, WorkSessionEndReason::HumanInactivityStaff);
        $this->timeoutEvent($agent, WorkSessionEndReason::HumanInactivityStaff, '11:00:00', $session->id);
        $this->timeoutEvent($agent, WorkSessionEndReason::AwayTimeout, '11:00:05', $session->id);

        $this->assertSame(1, $this->report()->staff[0]->autoLogouts);
    }

    public function test_null_work_session_id_fallback_keeps_distinct_events(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Null Session');
        $this->timeoutEvent($agent, WorkSessionEndReason::AwayTimeout, '12:00:00');
        $this->timeoutEvent($agent, WorkSessionEndReason::HumanInactivityStaff, '14:00:00');
        $session = $this->endedSession($agent, WorkSessionEndReason::AwayTimeout, '15:00:00');
        $this->timeoutEvent($agent, WorkSessionEndReason::AwayTimeout, '15:00:00');
        $this->timeoutEvent($agent, WorkSessionEndReason::HumanInactivityStaff, '16:00:00');
        $this->timeoutEvent($agent, WorkSessionEndReason::HumanInactivityStaff, '16:00:00');

        $this->assertNotNull($session->id);
        // 12:00 away event, 14:00 human event, and the 15:00 session. The 16:00
        // human orphans echo that away session because no later login exists.
        $this->assertSame(3, $this->report()->staff[0]->autoLogouts);
    }

    public function test_super_admin_is_excluded_from_staff_auto_logout_totals(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ranked Agent');
        $owner = $this->staff(RolePermissionSeeder::ROLE_SUPERADMIN, 'Owner Timeout');
        $admin = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Admin Owner');
        $admin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->endedSession($agent, WorkSessionEndReason::AwayTimeout, '11:00:00');
        $ownerSession = $this->endedSession($owner, WorkSessionEndReason::HumanInactivityStaff, '12:00:00');
        $this->timeoutEvent($owner, WorkSessionEndReason::HumanInactivitySuperAdmin, '12:00:00', $ownerSession->id);
        $this->timeoutEvent($owner, WorkSessionEndReason::AwayTimeout, '12:30:00');
        $adminSession = $this->endedSession($admin, WorkSessionEndReason::AwayTimeout, '13:00:00');
        $this->timeoutEvent($admin, WorkSessionEndReason::HumanInactivityStaff, '13:00:00', $adminSession->id);

        $report = $this->report();

        $this->assertSame(['Ranked Agent'], array_map(fn ($row) => $row->name, $report->staff));
        $this->assertSame(1, $report->staff[0]->autoLogouts);
        $this->assertSame(1, $report->totalStaffAutoLogouts);
    }

    public function test_legacy_cleanup_is_excluded_and_system_totals_are_separate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Case Agent');
        $this->workSession($agent, 60, '10:00:00', '11:00:00');
        $this->manual($agent, 2);
        $this->miss($agent, 1, ServiceCaseAutoCloseRule::OverdueAppointment3d);
        $this->miss($agent, 1, ServiceCaseAutoCloseRule::Idle7d);

        $incident = $this->openCase($agent, ['order_id' => 'RD-LEGACY'])[1];
        ServiceCaseClosureAttribution::query()->create([
            'incident_id' => $incident->id,
            'closed_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
            'actor_user_id' => null,
            'actor_class' => ServiceCaseClosureActorClass::System,
            'source' => ServiceCaseClosureSource::LegacyBacklogCleanup,
            'missed_by_user_id' => $agent->id,
        ]);
        $unassigned = $this->openCase($agent, ['order_id' => 'RD-NONE'])[1];
        ServiceCaseClosureAttribution::query()->create([
            'incident_id' => $unassigned->id,
            'closed_at' => Carbon::parse('2026-12-03 12:30:00', 'Asia/Kolkata'),
            'actor_user_id' => null,
            'actor_class' => ServiceCaseClosureActorClass::System,
            'source' => ServiceCaseClosureSource::AutoClosedAgentMiss,
            'rule_code' => ServiceCaseAutoCloseRule::Idle7d,
            'missed_by_user_id' => null,
        ]);
        $inactive = $this->openCase($agent, ['order_id' => 'RD-INACTIVE'])[1];
        ServiceCaseClosureAttribution::query()->create([
            'incident_id' => $inactive->id,
            'closed_at' => Carbon::parse('2026-12-03 13:00:00', 'Asia/Kolkata'),
            'actor_user_id' => null,
            'actor_class' => ServiceCaseClosureActorClass::System,
            'source' => ServiceCaseClosureSource::AutoClosedCustomerInactive,
            'missed_by_user_id' => null,
        ]);

        $report = $this->report();

        $this->assertSame(2, $report->staff[0]->manualClosed);
        $this->assertSame(2, $report->staff[0]->agentMissTotal);
        $this->assertSame(1, $report->staff[0]->overdueMiss);
        $this->assertSame(1, $report->staff[0]->idleMiss);
        $this->assertSame(1, $report->unassignedMiss);
        $this->assertSame(1, $report->customerInactive);
    }

    public function test_pre_telemetry_period_does_not_present_missing_data_as_zero(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 18:30:00', 'Asia/Kolkata'));
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Early Agent');
        $this->workSession($agent, 999, '10:00:00', '11:00:00');

        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('daily', null, now()),
        );
        $group = app(AgentPerformanceGroupFormatter::class)->render($report);
        config(['agent_performance_telegram.owner_compact_mode' => false]);
        $detail = app(AgentPerformanceSuperAdminFormatter::class)->render($report);

        $this->assertNull($report->staff[0]->activeSeconds);
        $this->assertNull($report->staff[0]->manualClosed);
        $this->assertStringContainsString('1  Early        —        —', $group);
        $this->assertStringNotContainsString('0h', $group);
        $this->assertStringContainsString('2026-07-01', $detail);
        $this->assertStringContainsString('2026-12-03', $detail);
        $this->assertStringNotContainsString('2026-07-01', $group);
    }

    public function test_partial_week_counts_only_the_covered_slice(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'July Agent');
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-06-30',
            'login_at' => Carbon::parse('2026-06-30 10:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-06-30 12:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => 7200,
            'idle_duration_seconds' => 0,
        ]);
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-07-02',
            'login_at' => Carbon::parse('2026-07-02 10:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-07-02 11:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => 1800,
            'idle_duration_seconds' => 0,
        ]);

        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('weekly', '2026-07-06'),
        );

        $this->assertTrue($report->window->sessionsPartial);
        $this->assertFalse($report->window->attributionsCovered);
        $this->assertSame(1800, $report->staff[0]->activeSeconds);
        $this->assertNull($report->staff[0]->manualClosed);
        $this->assertNotNull($report->window->coverageFootnote());
    }

    public function test_group_message_omits_private_detail_and_keeps_rank_order(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $first = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ada');
        $second = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Bea');
        $this->workSession($first, 7200, '10:00:00', '12:00:00');
        $this->workSession($second, 3600, '10:00:00', '11:00:00');
        $this->manual($first, 4);
        $this->miss($second, 1, ServiceCaseAutoCloseRule::Idle7d);
        $inactive = $this->openCase($first, ['order_id' => 'RD-SYS'])[1];
        ServiceCaseClosureAttribution::query()->create([
            'incident_id' => $inactive->id,
            'closed_at' => Carbon::parse('2026-12-03 15:00:00', 'Asia/Kolkata'),
            'actor_class' => ServiceCaseClosureActorClass::System,
            'source' => ServiceCaseClosureSource::AutoClosedCustomerInactive,
        ]);

        $report = $this->report();
        $group = app(AgentPerformanceGroupFormatter::class)->render($report);
        config(['agent_performance_telegram.owner_compact_mode' => true]);
        $detail = app(AgentPerformanceSuperAdminFormatter::class)->render($report);

        $this->assertStringContainsString('1  Ada          2:00     0', $group);
        $this->assertStringContainsString('2  Bea          1:00     0', $group);
        $this->assertStringContainsString('L Logouts', $group);
        $this->assertStringNotContainsString('01s', $group);
        $this->assertStringNotContainsString('Ranking is based on Active Desk Time.', $group);
        $this->assertStringContainsString('18:30 IST', $group);
        $this->assertStringNotContainsString('Unassigned', $group);
        $this->assertStringNotContainsString('Customer-inactive', $group);
        $this->assertStringNotContainsString('Overdue', $group);
        $this->assertStringNotContainsString('Idle 7d', $group);
        $this->assertStringNotContainsString('System summary', $group);
        $this->assertStringNotContainsString('human_inactivity', $group);

        $this->assertStringContainsString('Daily ·', $detail);
        $this->assertStringContainsString('<pre>', $detail);
        $this->assertStringContainsString('System:', $detail);
        $this->assertStringContainsString('auto-close', $detail);
        $this->assertStringNotContainsString('Overdue appointment 3d:', $detail);
        $this->assertStringNotContainsString('Unassigned missed:', $detail);

        config(['agent_performance_telegram.owner_compact_mode' => false]);
        $full = app(AgentPerformanceSuperAdminFormatter::class)->render($report);
        $this->assertStringContainsString('Overdue appointment 3d: 0', $full);
        $this->assertStringContainsString('Idle 7d: 1', $full);
        $this->assertStringContainsString('Auto-logouts (15m):', $full);
        $this->assertLessThanOrEqual(4096, mb_strlen($group));
        $this->assertLessThanOrEqual(4096, mb_strlen($detail));
    }

    public function test_daily_window_keeps_evening_and_night_hours_without_double_counting(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $night = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Night');
        $evening = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'EveningOnly');
        $evening->forceFill(['bonvoice_extension' => '08448423017'])->save();
        $split = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Split');
        $ghost = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ghost');
        $leaveToday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'LeaveToday');
        $leaveYesterday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'LeaveYesterday');
        $ping = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ping');
        $pong = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Pong');

        $this->workSession($night, 16200, '2026-12-02 19:00:00', '2026-12-02 23:30:00', absolute: true);
        $this->workSession($night, 7200, '2026-12-03 00:00:00', '2026-12-03 02:00:00', absolute: true);
        $this->workSession($evening, 16200, '2026-12-02 19:00:00', '2026-12-02 23:30:00', absolute: true);
        $this->workSession($split, 7200, '2026-12-02 17:00:00', '2026-12-02 19:00:00', absolute: true);
        $this->leaveOn($leaveToday, '2026-12-03', '2026-12-03');
        $this->leaveOn($leaveYesterday, '2026-12-02', '2026-12-02');
        $this->timeoutAt($ping, '2026-12-03 18:30:00');
        $this->timeoutAt($pong, '2026-12-02 19:00:00');
        $this->callAt($evening, 'evening-inside', '2026-12-02 20:00:00');
        $this->callAt($evening, 'evening-boundary', '2026-12-03 18:30:00');

        $resolver = app(AgentPerformanceWindowResolver::class);
        $aggregator = app(AgentPerformanceAggregator::class);
        $todayWindow = $resolver->resolve('daily', null, now());
        $yesterdayWindow = $resolver->resolve('daily', '2026-12-02');
        $tomorrowWindow = $resolver->resolve('daily', '2026-12-04');
        $today = $this->byName($aggregator->aggregate($todayWindow));
        $yesterday = $this->byName($aggregator->aggregate($yesterdayWindow));
        $tomorrow = $this->byName($aggregator->aggregate($tomorrowWindow));

        $this->assertSame(23400, $today['Night']->activeSeconds);
        $this->assertSame(16200, $today['EveningOnly']->activeSeconds);
        $this->assertSame(1800, $today['Split']->activeSeconds);
        $this->assertSame(5400, $yesterday['Split']->activeSeconds);
        $this->assertSame(0, $tomorrow['Split']->activeSeconds);
        $this->assertSame(7200, $today['Split']->activeSeconds + $yesterday['Split']->activeSeconds);
        $this->assertSame(0, $yesterday['Night']->activeSeconds);
        $this->assertSame(0, $tomorrow['Night']->activeSeconds);
        $this->assertSame(0, $today['Ping']->autoLogouts);
        $this->assertSame(1, $tomorrow['Ping']->autoLogouts);
        $this->assertSame(0, $yesterday['Ping']->autoLogouts);
        $this->assertSame(1, $today['Pong']->autoLogouts);
        $this->assertSame(0, $tomorrow['Pong']->autoLogouts);
        $this->assertSame(0, $yesterday['Pong']->autoLogouts);

        $calls = app(TeamActivityCallMetricsService::class);
        $todayCalls = $calls->forUsersBetween([$evening->id], $todayWindow->startsAt, $todayWindow->endsAt, true);
        $tomorrowCalls = $calls->forUsersBetween([$evening->id], $tomorrowWindow->startsAt, $tomorrowWindow->endsAt, true);
        $this->assertSame(1, $todayCalls[$evening->id]->totalCount);
        $this->assertSame(1, $tomorrowCalls[$evening->id]->totalCount);

        $message = implode("\n", app(AgentPerformanceTelegramService::class)->run('daily', null, 'group', true)['group_messages']);

        $this->assertStringContainsString('1  Night        6:30     0', $message);
        $this->assertStringContainsString('2  EveningOnly  4:30     0', $message);
        $this->assertStringContainsString('3  Split        0:30     0', $message);
        $this->assertStringContainsString('Leave: LeaveToday', $message);
        $this->assertStringNotContainsString('Leave: LeaveYesterday', $message);
        $this->assertStringContainsString('Not logged in: Ghost, LeaveYesterday, Ping, Pong', $message);
        $this->assertStringNotContainsString('EveningOnly,', $message);
        $this->assertStringContainsString('★ Calls: EveningOnly (1)', $message);
        $this->assertStringContainsString('L Logouts', $message);
        $this->assertStringContainsString('Night', $message);
        $this->assertNotNull($ghost->id);
    }

    public function test_dry_run_prints_messages_without_http_or_receipts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Preview Agent');
        Http::fake();

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--dry-run' => true,
            '--audience' => 'all',
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Common Group Leaderboard 1/1', $output);
        $this->assertStringContainsString('1  Preview    ', $output);
        $this->assertStringContainsString('<pre>', $output);
        $this->assertStringContainsString('Super Admin Detailed Report 1/1', $output);
        $this->assertStringContainsString('Dry-run only.', $output);
        $this->assertStringNotContainsString('Sunday Duty', $output);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_monday_daily_run_sends_sunday_duty_before_the_monday_leaderboard(): void
    {
        $this->seedSundayDutyDesk();
        $resolver = app(AgentPerformanceWindowResolver::class);
        $monday = $resolver->resolve('daily', null, now());
        $sunday = $resolver->sundayDutyWindow($monday);
        $this->assertNotNull($sunday);
        $this->assertTrue($sunday->endsAt->equalTo($monday->startsAt));
        $this->assertSame('2026-12-05 18:30:00', $sunday->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 18:30:00', $monday->endsAt->format('Y-m-d H:i:s'));

        Http::fake();
        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'all',
            '--dry-run' => true,
        ]);
        $output = Artisan::output();
        $sundayAt = strpos($output, 'Sunday Duty · 6 Dec 2026');
        $mondayAt = strpos($output, 'Daily · 7 Dec · 18:30 IST');

        $this->assertSame(0, $exit);
        $this->assertNotFalse($sundayAt);
        $this->assertNotFalse($mondayAt);
        $this->assertLessThan($mondayAt, $sundayAt);
        $this->assertStringContainsString('Super Admin Detailed Report', $output);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());

        $preview = app(AgentPerformanceTelegramService::class)->run('daily', null, 'group', true);
        $sundayMessage = implode("\n", $preview['sunday_duty_messages']);
        $mondayMessage = implode("\n", $preview['group_messages']);

        $this->assertStringContainsString('Sunday Duty · 6 Dec 2026', $sundayMessage);
        $this->assertStringContainsString('#  Name         Act      L', $sundayMessage);
        $this->assertStringContainsString('Sentry', $sundayMessage);
        $this->assertStringContainsString('2:00', $sundayMessage);
        $this->assertStringContainsString('Closer', $sundayMessage);
        $this->assertStringNotContainsString('IdleIn', $sundayMessage);
        $this->assertStringNotContainsString('Glance', $sundayMessage);
        $this->assertStringContainsString('L Logouts', $sundayMessage);
        $this->assertStringNotContainsString('OffDuty', $sundayMessage);
        $this->assertStringNotContainsString('Boundary', $sundayMessage);
        $this->assertStringNotContainsString('Weekday', $sundayMessage);
        $this->assertStringNotContainsString('Leave:', $sundayMessage);
        $this->assertStringNotContainsString('Not logged in:', $sundayMessage);
        $this->assertStringContainsString('Daily · 7 Dec · 18:30 IST', $mondayMessage);
        $this->assertStringContainsString('Boundary', $mondayMessage);
        $this->assertStringContainsString('Weekday', $mondayMessage);
        $this->assertStringNotContainsString('Sunday Duty', $mondayMessage);

        $superadmin = app(AgentPerformanceTelegramService::class)->run('daily', null, 'superadmin', true);
        $this->assertStringContainsString('Sunday Duty · 6 Dec 2026', implode("\n", $superadmin['sunday_duty_messages']));
        $this->assertStringContainsString('Sentry', implode("\n", $superadmin['sunday_duty_messages']));
        $this->assertSame([], $superadmin['group_messages']);
        $this->assertStringNotContainsString('Sunday Duty', implode("\n", $superadmin['superadmin_messages']));
    }

    public function test_monday_daily_run_skips_sunday_duty_when_nobody_worked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        $this->staff(RolePermissionSeeder::ROLE_AGENT, 'OffDuty');
        $weekday = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Weekday');
        $this->workSession($weekday, 3600, '2026-12-07 10:00:00', '2026-12-07 11:00:00', 0, true);
        $this->leaveOn($weekday, '2026-12-06', '2026-12-06');
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 8]], 200),
        ]);

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
        ]);

        $this->assertSame(0, $exit);
        $texts = [];
        Http::recorded()->each(function ($pair) use (&$texts): void {
            $texts[] = (string) $pair[0]->data()['text'];
        });
        $this->assertCount(1, $texts);
        $this->assertStringNotContainsString('Sunday Duty', $texts[0]);
        $this->assertStringContainsString('Daily · 7 Dec · 18:30 IST', $texts[0]);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()->where('period', 'daily')->where('window_key', '2026-12-07')->exists());
        $this->assertFalse(AgentPerformanceTelegramReceipt::query()->where('period', AgentPerformanceTelegramService::PERIOD_SUNDAY_DUTY)->exists());
    }

    public function test_tuesday_through_saturday_daily_run_sends_only_the_normal_leaderboard(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Weekday');

        foreach (['2026-12-08', '2026-12-12'] as $day) {
            Carbon::setTestNow(Carbon::parse($day.' 18:30:00', 'Asia/Kolkata'));
            $this->workSession($agent, 3600, $day.' 10:00:00', $day.' 11:00:00', 0, true);
            $result = app(AgentPerformanceTelegramService::class)->run('daily', null, 'group', true);

            $this->assertSame([], $result['sunday_duty_messages'], $day);
            $this->assertStringContainsString('Daily ·', implode("\n", $result['group_messages']));
            $this->assertStringNotContainsString('Sunday Duty', implode("\n", $result['group_messages']));
        }

        Carbon::setTestNow(Carbon::parse('2026-12-08 18:30:00', 'Asia/Kolkata'));
        Http::fake();
        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
            '--dry-run' => true,
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('Sunday Duty', $output);
        $this->assertStringContainsString('Daily · 8 Dec · 18:30 IST', $output);
        Http::assertNothingSent();
    }

    public function test_monday_daily_rerun_does_not_resend_sunday_duty(): void
    {
        $this->seedSundayDutyDesk();
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 44]], 200),
        ]);

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
        ]);

        $texts = [];
        Http::recorded()->each(function ($pair) use (&$texts): void {
            $texts[] = (string) $pair[0]->data()['text'];
            $this->assertSame('HTML', $pair[0]->data()['parse_mode'] ?? null);
        });

        $this->assertSame(0, $exit);
        $this->assertCount(2, $texts);
        $this->assertStringContainsString('Sunday Duty · 6 Dec 2026', $texts[0]);
        $this->assertStringNotContainsString('OffDuty', $texts[0]);
        $this->assertStringContainsString('Daily · 7 Dec · 18:30 IST', $texts[1]);
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('period', AgentPerformanceTelegramService::PERIOD_SUNDAY_DUTY)
            ->where('window_key', '2026-12-06')
            ->where('audience', 'group')
            ->exists());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('period', 'daily')
            ->where('window_key', '2026-12-07')
            ->where('audience', 'group')
            ->exists());

        Http::fake();
        $retry = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
        ]);

        $this->assertSame(0, $retry);
        Http::assertNothingSent();
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_oversized_group_html_does_not_send_or_write_a_receipt(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
        $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Visible Agent');
        $this->mock(AgentPerformanceGroupFormatter::class, function ($mock): void {
            $mock->shouldReceive('chunks')->once()->andReturnUsing(function () use ($mock): array {
                $mock->chunkError = 'The leaderboard table could not be split into valid HTML messages.';

                return [];
            });
        });
        Http::fake();

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
        ]);

        $this->assertSame(1, $exit);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_flags_off_sends_nothing(): void
    {
        Http::fake();
        $exit = Artisan::call('operations:send-agent-performance-telegram', ['--period' => 'daily']);

        $this->assertSame(0, $exit);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_invalid_group_chat_sends_nothing_including_superadmin(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.superadmin_enabled' => true,
            'agent_performance_telegram.group_chat_id' => 'not-a-chat',
        ]);
        $this->superAdmin('900001');
        Http::fake();

        $exit = Artisan::call('operations:send-agent-performance-telegram', ['--audience' => 'all']);

        $this->assertSame(1, $exit);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_daily_group_post_does_not_also_dm_the_owner(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.superadmin_enabled' => true,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Visible Agent');
        $agent->forceFill(['telegram_chat_id' => '900222'])->save();
        $this->superAdmin('900111');
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 44]], 200),
        ]);

        $exit = Artisan::call('operations:send-agent-performance-telegram', ['--audience' => 'all']);

        $this->assertSame(0, $exit);
        $chatIds = [];
        Http::recorded()->each(function ($pair) use (&$chatIds): void {
            $payload = $pair[0]->data();
            $chatIds[] = (string) $payload['chat_id'];
            $this->assertSame('HTML', $payload['parse_mode'] ?? null);
            $this->assertStringContainsString('<pre>', (string) $payload['text']);
        });
        $this->assertSame(['-1001234567890'], $chatIds);
        $this->assertNotContains('900222', $chatIds);
        $this->assertNotContains('900111', $chatIds);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()->where('audience', 'group')->where('target_id', '-1001234567890')->exists());
        $this->assertFalse(AgentPerformanceTelegramReceipt::query()->where('audience', 'superadmin')->exists());

        Http::fake();
        Artisan::call('operations:send-agent-performance-telegram', ['--audience' => 'all']);
        Http::assertNothingSent();
    }

    public function test_weekly_monthly_and_fy_send_only_owner_dm_when_period_group_switches_are_off(): void
    {
        $owner = $this->superAdmin('900777');
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'BoardAgent');
        $this->workSession($agent, 3600, '2026-12-06 10:00:00', '2026-12-06 11:00:00', 0, true);
        $this->workSession($agent, 3600, '2026-12-06 22:00:00', '2026-12-06 23:00:00', 0, true);
        $this->workSession($agent, 3600, '2026-11-02 10:00:00', '2026-11-02 11:00:00', 0, true);
        $this->workSession($agent, 3600, '2026-06-01 10:00:00', '2026-06-01 11:00:00', 0, true);
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_daily_enabled' => false,
            'agent_performance_telegram.group_weekly_enabled' => false,
            'agent_performance_telegram.group_monthly_enabled' => false,
            'agent_performance_telegram.group_fy_enabled' => false,
            'agent_performance_telegram.superadmin_enabled' => true,
            'agent_performance_telegram.owner_compact_mode' => false,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);

        $clocks = [
            'weekly' => '2026-12-07 09:30:00',
            'monthly' => '2026-12-01 10:00:00',
            'fy' => '2027-04-01 10:15:00',
        ];

        foreach ($clocks as $period => $clock) {
            Carbon::setTestNow(Carbon::parse($clock, 'Asia/Kolkata'));
            AgentPerformanceTelegramReceipt::query()->delete();
            Http::fake([
                'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 70]], 200),
            ]);

            $exit = Artisan::call('operations:send-agent-performance-telegram', [
                '--period' => $period,
                '--audience' => 'all',
            ]);

            $this->assertSame(0, $exit, $period);
            $chats = [];
            Http::recorded()->each(function ($pair) use (&$chats): void {
                $chats[] = (string) $pair[0]->data()['chat_id'];
                $this->assertStringContainsString('BoardAgent', (string) $pair[0]->data()['text']);
            });
            $this->assertSame(['900777'], $chats, $period);
            $this->assertNotContains('-1001234567890', $chats, $period);
            $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->where('period', $period)->where('audience', 'group')->count(), $period);
            $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->where('period', $period)->where('audience', 'superadmin')->where('target_id', (string) $owner->id)->count(), $period);

            $preview = app(AgentPerformanceTelegramService::class)->run($period, null, 'all', true);
            $this->assertSame([], $preview['group_messages'], $period);
            $this->assertNotEmpty($preview['superadmin_messages'], $period);
        }
    }

    public function test_group_periods_skip_the_owner_dm_when_period_group_switch_is_on_and_daily_stays_owner_only(): void
    {
        $owner = $this->superAdmin('900777');
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'BoardAgent');
        $this->workSession($agent, 3600, '2026-12-06 10:00:00', '2026-12-06 11:00:00', 0, true);
        $this->workSession($agent, 3600, '2026-12-06 22:00:00', '2026-12-06 23:00:00', 0, true);
        $this->workSession($agent, 3600, '2026-11-02 10:00:00', '2026-11-02 11:00:00', 0, true);
        $this->workSession($agent, 3600, '2026-06-01 10:00:00', '2026-06-01 11:00:00', 0, true);
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_daily_enabled' => false,
            'agent_performance_telegram.group_weekly_enabled' => true,
            'agent_performance_telegram.group_monthly_enabled' => true,
            'agent_performance_telegram.group_fy_enabled' => true,
            'agent_performance_telegram.superadmin_enabled' => true,
            'agent_performance_telegram.owner_compact_mode' => false,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);

        $clocks = [
            'weekly' => '2026-12-07 09:30:00',
            'monthly' => '2026-12-01 10:00:00',
            'fy' => '2027-04-01 10:15:00',
        ];

        foreach ($clocks as $period => $clock) {
            Carbon::setTestNow(Carbon::parse($clock, 'Asia/Kolkata'));
            AgentPerformanceTelegramReceipt::query()->delete();
            Http::fake([
                'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 70]], 200),
            ]);

            $exit = Artisan::call('operations:send-agent-performance-telegram', [
                '--period' => $period,
                '--audience' => 'all',
            ]);

            $this->assertSame(0, $exit, $period);
            $chats = [];
            Http::recorded()->each(function ($pair) use (&$chats): void {
                $chats[] = (string) $pair[0]->data()['chat_id'];
                $this->assertStringContainsString('BoardAgent', (string) $pair[0]->data()['text']);
            });
            $this->assertSame(['-1001234567890'], $chats, $period);
            $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->where('period', $period)->where('audience', 'group')->count(), $period);
            $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->where('period', $period)->where('audience', 'superadmin')->count(), $period);
        }

        Carbon::setTestNow(Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 71]], 200),
        ]);

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'all',
        ]);

        $this->assertSame(0, $exit);
        $chats = [];
        $texts = [];
        Http::recorded()->each(function ($pair) use (&$chats, &$texts): void {
            $chats[] = (string) $pair[0]->data()['chat_id'];
            $texts[] = (string) $pair[0]->data()['text'];
        });
        $joined = implode("\n", $texts);

        $this->assertNotContains('-1001234567890', $chats);
        $this->assertContains('900777', $chats);
        $this->assertNotContains((string) $owner->id, $chats);
        $this->assertStringContainsString('Sunday Duty · 6 Dec 2026', $joined);
        $this->assertStringContainsString('BoardAgent', $joined);
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->where('period', 'daily')->where('audience', 'group')->count());
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->where('period', AgentPerformanceTelegramService::PERIOD_SUNDAY_DUTY)->where('audience', 'group')->count());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('period', 'daily')
            ->where('audience', 'superadmin')
            ->where('target_id', (string) $owner->id)
            ->exists());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('period', AgentPerformanceTelegramService::PERIOD_SUNDAY_DUTY)
            ->where('audience', 'superadmin')
            ->where('target_id', (string) $owner->id)
            ->exists());
    }

    public function test_partial_superadmin_failure_records_only_the_successful_target(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.superadmin_enabled' => true,
        ]);
        $first = $this->superAdmin('900301');
        $second = $this->superAdmin('900302');
        $calls = 0;
        $failSecond = true;
        Http::fake(function () use (&$calls, &$failSecond) {
            $calls++;

            if ($failSecond && $calls === 2) {
                return Http::response(['ok' => false, 'description' => 'rejected'], 500);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => $calls]], 200);
        });

        $exit = Artisan::call('operations:send-agent-performance-telegram', ['--audience' => 'superadmin']);

        $this->assertSame(1, $exit);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());

        $failSecond = false;
        $retry = Artisan::call('operations:send-agent-performance-telegram', ['--audience' => 'superadmin']);

        $this->assertSame(0, $retry);
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertSame(3, $calls);
        $this->assertEqualsCanonicalizing(
            [(string) $first->id, (string) $second->id],
            AgentPerformanceTelegramReceipt::query()->pluck('target_id')->all(),
        );
    }

    public function test_weekly_board_active_percent_excludes_weekly_off_holiday_and_approved_leave(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata'));
        $ada = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ada');
        $cara = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Cara');
        $bea = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Bea');
        $this->shift($ada);
        $this->shift($cara);
        CompanyHoliday::query()->create([
            'holiday_date' => '2026-12-02',
            'name' => 'Foundation Day',
            'type' => CompanyHolidayType::Company,
        ]);
        $this->leaveOn($ada, '2026-12-03', '2026-12-03');
        $this->leaveOn($ada, '2026-12-04', '2026-12-04', LeaveDuration::HalfDay);
        $this->leaveOn($cara, '2026-11-30', '2026-11-30', LeaveDuration::FullDay, LeaveRequestStatus::Pending);
        $this->workSession($ada, intdiv(3 * 8 * 3600, 2), '2026-11-30 10:00:00', '2026-12-05 18:00:00', 0, true);
        $this->workSession($cara, 10000, '2026-11-30 10:00:00', '2026-12-05 18:00:00', 0, true);
        $this->workSession($bea, 100, '2026-11-30 10:00:00', '2026-11-30 12:00:00', 0, true);

        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('weekly', null, now()),
        );
        $rows = $this->byName($report);
        $group = app(AgentPerformanceGroupFormatter::class)->render($report);

        $this->assertSame(3 * 8 * 3600, $rows['Ada']->scheduledShiftSeconds);
        $this->assertSame(intdiv(3 * 8 * 3600, 2), $rows['Ada']->activeSeconds);
        $this->assertSame(5 * 8 * 3600, $rows['Cara']->scheduledShiftSeconds);
        $this->assertSame(10000, $rows['Cara']->activeSeconds);
        $this->assertSame(0, $rows['Bea']->scheduledShiftSeconds);
        $this->assertStringContainsString("#  Name         Act       %\n1  Ada          12:00   50%\n2  Cara         2:46     7%\n3  Bea          0:01      —\n</pre>", $group);
        $this->assertStringContainsString('% Active of shift', $group);
        $this->assertStringNotContainsString('L Logouts', $group);

        $daily = app(AgentPerformanceGroupFormatter::class)->render(
            app(AgentPerformanceAggregator::class)->aggregate(
                app(AgentPerformanceWindowResolver::class)->resolve('daily', null, now()),
            ),
        );
        $this->assertStringContainsString('#  Name         Act      L', $daily);
        $this->assertStringContainsString('L Logouts', $daily);
        $this->assertStringNotContainsString('% Active of shift', $daily);
    }

    public function test_monthly_board_active_percent_uses_scheduled_shift_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kolkata'));
        $monthly = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Monthly');
        $this->shift($monthly);
        $scheduled = 25 * 8 * 3600;
        $this->workSession($monthly, intdiv($scheduled, 2), '2026-11-02 10:00:00', '2026-11-20 10:00:00', 0, true);

        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('monthly', '2026-12-01'),
        );
        $group = app(AgentPerformanceGroupFormatter::class)->render($report);

        $this->assertSame($scheduled, $report->staff[0]->scheduledShiftSeconds);
        $this->assertSame(intdiv($scheduled, 2), $report->staff[0]->activeSeconds);
        $this->assertStringContainsString("#  Name         Act       %\n1  Monthly      100:00  50%\n</pre>", $group);
        $this->assertStringContainsString('% Active of shift', $group);
        $this->assertStringNotContainsString('L Logouts', $group);
    }

    public function test_fy_board_active_percent_uses_scheduled_shift_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:15:00', 'Asia/Kolkata'));
        $year = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Year');
        $this->shift($year);
        CompanyHoliday::query()->create([
            'holiday_date' => '2026-08-15',
            'name' => 'Independence Day',
            'type' => CompanyHolidayType::National,
        ]);
        $this->leaveOn($year, '2026-09-01', '2026-09-01');
        $scheduled = $this->weekdayShiftSeconds('2026-04-01', '2027-03-31', ['2026-08-15', '2026-09-01']);
        $active = 30 * 24 * 3600;
        $this->workSession($year, $active, '2026-08-16 00:00:00', '2026-09-15 00:00:00', 0, true);

        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('fy', '2027-04-01'),
        );
        $group = app(AgentPerformanceGroupFormatter::class)->render($report);
        $row = $report->staff[0];

        $this->assertSame($scheduled, $row->scheduledShiftSeconds);
        $this->assertSame($active, $row->activeSeconds);
        $this->assertGreaterThan($active, $scheduled);
        $this->assertStringContainsString('#  Name         Act       %', $group);
        $this->assertStringContainsString(((int) round(($active / $scheduled) * 100)).'%', $group);
        $this->assertStringContainsString('% Active of shift', $group);
        $this->assertStringNotContainsString('L Logouts', $group);
    }

    public function test_schedules_use_ist_and_the_master_flag_and_leave_auto_close_unchanged(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());
        $autoClose = $events->filter(
            fn (Event $event): bool => str_contains((string) $event->command, 'cases:auto-close-agent-miss'),
        );
        $this->assertCount(1, $autoClose);
        $this->assertSame('0 * * * *', $autoClose->first()->getExpression());

        $expectations = [
            'period=daily' => '30 18 * * 1-6',
            'period=weekly' => '30 9 * * 1',
            'period=monthly' => '0 10 1 * *',
            'period=fy' => '15 10 1 4 *',
        ];

        foreach ($expectations as $needle => $expression) {
            $matches = $events->filter(
                fn (Event $event): bool => str_contains((string) $event->command, 'operations:send-agent-performance-telegram')
                    && str_contains((string) $event->command, $needle),
            );
            $this->assertCount(1, $matches, $needle);
            $event = $matches->first();
            $this->assertSame($expression, $event->getExpression());
            $this->assertSame('Asia/Kolkata', $event->timezone);
            $this->assertTrue($event->withoutOverlapping);
        }

        config(['agent_performance_telegram.enabled' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        $this->assertTrue($this->performanceEvent('period=daily')->isDue(app()));
        $this->assertFalse($this->performanceEvent('period=daily')->filtersPass(app()));

        config(['agent_performance_telegram.enabled' => true]);
        $this->assertTrue($this->performanceEvent('period=daily')->filtersPass(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-06 18:30:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=daily')->isDue(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));
        $this->assertTrue($this->performanceEvent('period=weekly')->isDue(app()));
        $this->assertTrue($this->performanceEvent('period=weekly')->filtersPass(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=weekly')->isDue(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-08 09:30:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=weekly')->isDue(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kolkata'));
        $this->assertTrue($this->performanceEvent('period=monthly')->isDue(app()));
        $this->assertTrue($this->performanceEvent('period=monthly')->filtersPass(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=monthly')->isDue(app()));

        Carbon::setTestNow(Carbon::parse('2027-04-01 10:15:00', 'Asia/Kolkata'));
        $this->assertTrue($this->performanceEvent('period=fy')->isDue(app()));
        $this->assertTrue($this->performanceEvent('period=fy')->filtersPass(app()));
        Carbon::setTestNow(Carbon::parse('2027-04-02 10:15:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=fy')->isDue(app()));

        config(['agent_performance_telegram.enabled' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=weekly')->filtersPass(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=monthly')->filtersPass(app()));
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:15:00', 'Asia/Kolkata'));
        $this->assertFalse($this->performanceEvent('period=fy')->filtersPass(app()));
    }

    public function test_weekly_window_counts_sunday_work_through_235959_and_not_monday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));
        $sunday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'SundayWorker');
        $monday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'MondayWorker');
        $this->workSession($sunday, 3600, '2026-12-06 22:00:00', '2026-12-06 23:00:00', 0, true);
        $this->workSession($monday, 1800, '2026-12-07 00:10:00', '2026-12-07 00:40:00', 0, true);

        $window = app(AgentPerformanceWindowResolver::class)->resolve('weekly', null, now());
        $this->assertSame('2026-11-30 00:00:00', $window->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 23:59:59', $window->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame(Carbon::SUNDAY, $window->endsAt->dayOfWeek);

        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            if (str_contains($query->sql, 'work_sessions')) {
                $sql[] = strtolower($query->sql);
            }
        });

        $rows = $this->byName(app(AgentPerformanceAggregator::class)->aggregate($window));

        $this->assertSame(3600, $rows['SundayWorker']->activeSeconds);
        $this->assertSame(0, $rows['MondayWorker']->activeSeconds);
        $sessionSql = array_values(array_filter(
            $sql,
            fn (string $statement): bool => str_contains($statement, 'active_duration_seconds'),
        ));
        $this->assertNotEmpty($sessionSql);
        foreach ($sessionSql as $statement) {
            $this->assertStringNotContainsString('select *', $statement);
            $this->assertStringNotContainsString('last_activity_at', $statement);
            $this->assertStringNotContainsString('cases_handled_count', $statement);
        }
    }

    public function test_daily_skips_the_group_when_group_daily_is_off_and_owner_gets_full_report_plus_sunday_duty(): void
    {
        $this->seedSundayDutyDesk();
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_daily_enabled' => false,
            'agent_performance_telegram.superadmin_enabled' => true,
            'agent_performance_telegram.owner_compact_mode' => false,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
        $owner = $this->superAdmin('900777');
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 55]], 200),
        ]);

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'all',
        ]);

        $this->assertSame(0, $exit);
        $texts = [];
        $chats = [];
        Http::recorded()->each(function ($pair) use (&$texts, &$chats): void {
            $chats[] = (string) $pair[0]->data()['chat_id'];
            $texts[] = (string) $pair[0]->data()['text'];
        });
        $joined = implode("\n", $texts);

        $this->assertNotContains('-1001234567890', $chats);
        $this->assertContains('900777', $chats);
        $this->assertStringContainsString('Sunday Duty · 6 Dec 2026', $joined);
        $this->assertStringContainsString('Sentry', $joined);
        $this->assertStringContainsString('Auto-logouts (15m):', $joined);
        $this->assertStringNotContainsString('Top 3', $joined);
        $this->assertFalse(AgentPerformanceTelegramReceipt::query()->where('audience', 'group')->exists());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('period', AgentPerformanceTelegramService::PERIOD_SUNDAY_DUTY)
            ->where('window_key', '2026-12-06')
            ->where('audience', 'superadmin')
            ->where('target_id', (string) $owner->id)
            ->exists());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('period', 'daily')
            ->where('window_key', '2026-12-07')
            ->where('audience', 'superadmin')
            ->where('target_id', (string) $owner->id)
            ->exists());
    }

    public function test_weekly_still_posts_to_the_group_when_daily_group_is_off(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));
        $worker = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'SundayWorker');
        $this->workSession($worker, 3600, '2026-12-06 22:00:00', '2026-12-06 23:00:00', 0, true);
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_daily_enabled' => false,
            'agent_performance_telegram.group_weekly_enabled' => true,
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 56]], 200),
        ]);

        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'weekly',
            '--audience' => 'group',
        ]);

        $this->assertSame(0, $exit);
        Http::assertSent(function ($request): bool {
            $body = (string) ($request->data()['text'] ?? '');

            return (string) ($request->data()['chat_id'] ?? '') === '-1001234567890'
                && str_contains($body, 'SundayWorker')
                && str_contains($body, 'Weekly');
        });
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()
            ->where('audience', 'group')
            ->where('period', 'weekly')
            ->exists());
        $this->assertFalse(AgentPerformanceTelegramReceipt::query()->where('period', 'daily')->exists());
    }

    public function test_command_raises_a_positive_cli_memory_limit_below_512m(): void
    {
        $previous = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '128M');
            $exit = Artisan::call('operations:send-agent-performance-telegram', [
                '--period' => 'weekly',
                '--audience' => 'superadmin',
                '--dry-run' => true,
            ]);

            $this->assertSame(0, $exit);
            $this->assertSame('512M', ini_get('memory_limit'));

            ini_set('memory_limit', '-1');
            Artisan::call('operations:send-agent-performance-telegram', [
                '--period' => 'weekly',
                '--audience' => 'superadmin',
                '--dry-run' => true,
            ]);
            $this->assertSame('-1', ini_get('memory_limit'));
        } finally {
            if (is_string($previous) && $previous !== '') {
                ini_set('memory_limit', $previous);
            }
        }
    }

    private function seedSundayDutyDesk(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        $sentry = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Sentry');
        $idle = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'IdleIn');
        $glance = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Glance');
        $closer = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Closer');
        $off = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'OffDuty');
        $boundary = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Boundary');
        $weekday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Weekday');
        $this->workSession($sentry, 7200, '2026-12-06 10:00:00', '2026-12-06 12:00:00', 0, true);
        $this->workSession($idle, 0, '2026-12-06 11:00:00', '2026-12-06 11:10:00', 600, true);
        $this->workSession($glance, 20, '2026-12-06 09:00:00', '2026-12-06 09:00:30', 0, true);
        $this->workSession($boundary, 7200, '2026-12-06 18:30:00', '2026-12-06 20:30:00', 0, true);
        $this->workSession($weekday, 3600, '2026-12-07 10:00:00', '2026-12-07 11:00:00', 0, true);
        $this->leaveOn($off, '2026-12-06', '2026-12-06');
        $incident = $this->openCase($closer, ['order_id' => 'RD-SUN-DUTY'])[1];
        ServiceCaseClosureAttribution::query()->create([
            'incident_id' => $incident->id,
            'closed_at' => Carbon::parse('2026-12-06 15:00:00', 'Asia/Kolkata'),
            'actor_user_id' => $closer->id,
            'actor_class' => ServiceCaseClosureActorClass::Agent,
            'source' => ServiceCaseClosureSource::Manual,
        ]);
    }

    private function performanceEvent(string $needle): Event
    {
        $event = collect(app(Schedule::class)->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'operations:send-agent-performance-telegram')
                && str_contains((string) $event->command, $needle),
        );
        $this->assertInstanceOf(Event::class, $event);

        return $event;
    }

    /**
     * @return array<string, AgentPerformanceStaffRow>
     */
    private function byName(AgentPerformanceReport $report): array
    {
        $rows = [];

        foreach ($report->staff as $row) {
            $rows[$row->name] = $row;
        }

        return $rows;
    }

    private function leaveOn(
        User $user,
        string $start,
        string $end,
        LeaveDuration $duration = LeaveDuration::FullDay,
        LeaveRequestStatus $status = LeaveRequestStatus::Approved,
    ): void {
        LeaveRequest::query()->create([
            'user_id' => $user->id,
            'start_date' => $start,
            'end_date' => $end,
            'reason' => 'Leave',
            'duration' => $duration,
            'status' => $status,
        ]);
    }

    private function shift(User $user): void
    {
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'short_break_count' => 0,
            'short_break_minutes' => 0,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);
    }

    /**
     * @param  list<string>  $excludedDates
     */
    private function weekdayShiftSeconds(string $start, string $end, array $excludedDates): int
    {
        $excluded = array_flip($excludedDates);
        $cursor = Carbon::parse($start, 'Asia/Kolkata')->startOfDay();
        $last = Carbon::parse($end, 'Asia/Kolkata')->startOfDay();
        $days = 0;

        while ($cursor->lte($last)) {
            if ($cursor->dayOfWeek !== Carbon::SUNDAY && ! isset($excluded[$cursor->toDateString()])) {
                $days++;
            }

            $cursor->addDay();
        }

        return $days * 8 * 3600;
    }

    private function timeoutAt(User $user, string $at): void
    {
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $user->id,
            'occurred_at' => Carbon::parse($at, 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivityStaff,
            'role_snapshot' => 'agent',
        ]);
    }

    private function callAt(User $user, string $id, string $at): void
    {
        BonvoiceCallEvent::query()->create([
            'call_id' => $id,
            'leg' => 'A',
            'customer_phone' => '9876500001',
            'destination_number' => $user->bonvoice_extension,
            'direction' => 'Inbound',
            'status' => 'ANSWERED',
            'call_type' => '2',
            'started_at' => Carbon::parse($at, 'Asia/Kolkata'),
            'payload' => [
                'callType' => '2',
                'HangupBy' => 'customer',
                'CallDuration' => '30',
            ],
        ]);
    }

    private function report(): AgentPerformanceReport
    {
        return app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('daily', null, now()),
        );
    }

    private function endedSession(User $user, WorkSessionEndReason $reason, string $logout = '11:00:00'): WorkSession
    {
        $session = $this->workSession($user, 100, '10:00:00', $logout);
        $session->forceFill(['ended_reason' => $reason])->save();

        return $session;
    }

    private function timeoutEvent(
        User $user,
        WorkSessionEndReason $reason,
        string $at,
        ?int $workSessionId = null,
    ): WorkSessionTimeoutEvent {
        return WorkSessionTimeoutEvent::query()->create([
            'user_id' => $user->id,
            'occurred_at' => Carbon::parse('2026-12-03 '.$at, 'Asia/Kolkata'),
            'reason' => $reason,
            'role_snapshot' => 'agent',
            'work_session_id' => $workSessionId,
        ]);
    }

    private function workSession(
        User $user,
        int $activeSeconds,
        string $login,
        ?string $logout,
        int $idleSeconds = 0,
        bool $absolute = false,
    ): WorkSession {
        $loginAt = $absolute
            ? Carbon::parse($login, 'Asia/Kolkata')
            : Carbon::parse('2026-12-03 '.$login, 'Asia/Kolkata');
        $logoutAt = null;

        if ($logout !== null) {
            $logoutAt = $absolute
                ? Carbon::parse($logout, 'Asia/Kolkata')
                : Carbon::parse('2026-12-03 '.$logout, 'Asia/Kolkata');
        }

        return WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => $loginAt->toDateString(),
            'login_at' => $loginAt,
            'logout_at' => $logoutAt,
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => $activeSeconds,
            'idle_duration_seconds' => $idleSeconds,
        ]);
    }

    private function manual(User $agent, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $incident = $this->openCase($agent, ['order_id' => 'RD-M-'.$agent->id.'-'.$i])[1];
            ServiceCaseClosureAttribution::query()->create([
                'incident_id' => $incident->id,
                'closed_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
                'actor_user_id' => $agent->id,
                'actor_class' => ServiceCaseClosureActorClass::Agent,
                'source' => ServiceCaseClosureSource::Manual,
            ]);
        }
    }

    private function miss(User $agent, int $count, ServiceCaseAutoCloseRule $rule): void
    {
        for ($i = 0; $i < $count; $i++) {
            $incident = $this->openCase($agent, ['order_id' => 'RD-A-'.$agent->id.'-'.$rule->value.'-'.$i])[1];
            ServiceCaseClosureAttribution::query()->create([
                'incident_id' => $incident->id,
                'closed_at' => Carbon::parse('2026-12-03 13:00:00', 'Asia/Kolkata'),
                'actor_user_id' => null,
                'actor_class' => ServiceCaseClosureActorClass::System,
                'source' => ServiceCaseClosureSource::AutoClosedAgentMiss,
                'rule_code' => $rule,
                'missed_by_user_id' => $agent->id,
            ]);
        }
    }

    private function staffTimeout(User $agent): void
    {
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $agent->id,
            'occurred_at' => Carbon::parse('2026-12-03 14:00:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivityStaff,
            'role_snapshot' => 'agent',
        ]);
    }

    private function superAdmin(string $chatId): User
    {
        $user = User::factory()->create([
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $user;
    }
}
