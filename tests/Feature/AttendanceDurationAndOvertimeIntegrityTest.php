<?php

namespace Tests\Feature;

use App\Enums\AttendanceDayStatus;
use App\Enums\WorkSessionEndReason;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkSession;
use App\Services\Operations\AttendanceRegisterService;
use App\Services\Operations\PresenceEngineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AttendanceDurationAndOvertimeIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'presence.active_threshold_minutes' => 5,
            'presence.away_timeout_minutes' => 15,
            'workforce_calendar.short_attendance_minutes' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_repeated_end_of_day_refreshes_do_not_inflate_open_session_durations(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-07 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgent();
        $engine = app(PresenceEngineService::class);
        $engine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-07 16:00:00', 'Asia/Kolkata'));
        $endOfDay = Carbon::parse('2026-07-07', 'Asia/Kolkata')->endOfDay();
        $session = WorkSession::query()->where('user_id', $agent->id)->firstOrFail();

        foreach ([1, 2, 3] as $ignored) {
            $engine->tickSession($session->fresh(), $endOfDay->copy(), hasActivity: false);
            app(AttendanceRegisterService::class)->refreshDay(
                user: $agent,
                workDate: Carbon::parse('2026-07-07', 'Asia/Kolkata'),
                referenceAt: $endOfDay->copy(),
                allowPreShiftSkip: false,
            );
        }

        $session->refresh();
        $this->assertDurationsStayInsideWallClock($session, Carbon::parse('2026-07-07 16:00:00', 'Asia/Kolkata'));
        $this->assertTrue($session->last_tick_at?->lte(now()));
        $this->assertLessThan(86_400, (int) $session->idle_duration_seconds);
        $this->assertLessThan(86_400, (int) $session->extra_idle_duration_seconds);

        Carbon::setTestNow(Carbon::parse('2026-07-07 16:20:00', 'Asia/Kolkata'));
        $engine->tickSession($session->fresh(), now(), hasActivity: false);
        $session->refresh();

        $this->assertDurationsStayInsideWallClock($session, now());
        $this->assertLessThanOrEqual(1800, (int) $session->lunch_duration_seconds);
        $this->assertLessThan(86_400, (int) $session->idle_duration_seconds);
    }

    public function test_rewind_after_a_future_cursor_clamps_lunch_idle_break_and_extra_idle(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-07 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgent();
        $engine = app(PresenceEngineService::class);
        $session = $engine->startSession($agent);
        $this->assertNotNull($session);

        Carbon::setTestNow(Carbon::parse('2026-07-07 16:20:00', 'Asia/Kolkata'));
        $session->update([
            'last_tick_at' => Carbon::parse('2026-07-07', 'Asia/Kolkata')->endOfDay(),
            'lunch_duration_seconds' => 9_000,
            'idle_duration_seconds' => 6_076_056,
            'extra_idle_duration_seconds' => 8_086_695,
            'active_duration_seconds' => 500_000,
            'break_duration_seconds' => 50_000,
        ]);

        $engine->tickSession($session->fresh(), now(), hasActivity: false);
        $session->refresh();

        $this->assertSame(
            '2026-07-07 16:20:00',
            $session->last_tick_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
        );
        $this->assertDurationsStayInsideWallClock($session, now());
        $this->assertLessThanOrEqual(1800, (int) $session->lunch_duration_seconds);
        $this->assertLessThan(86_400, (int) $session->idle_duration_seconds);
        $this->assertLessThan(86_400, (int) $session->extra_idle_duration_seconds);
        $this->assertSame(
            max(0, (int) $session->idle_duration_seconds - (int) $session->break_duration_seconds),
            (int) $session->extra_idle_duration_seconds,
        );
    }

    public function test_lunch_logout_and_post_shift_stay_completes_the_day_with_ten_minutes_overtime(): void
    {
        $agent = $this->createAgent();
        $engine = app(PresenceEngineService::class);

        Carbon::setTestNow(Carbon::parse('2026-07-07 09:00:00', 'Asia/Kolkata'));
        $engine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-07 13:30:00', 'Asia/Kolkata'));
        $morning = $engine->closeSession($agent, WorkSessionEndReason::ManualLogout);
        $this->assertNotNull($morning);
        $this->assertSame(0, (int) $morning->overtime_seconds);

        Carbon::setTestNow(Carbon::parse('2026-07-07 14:00:00', 'Asia/Kolkata'));
        $engine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-07 18:10:00', 'Asia/Kolkata'));
        $afternoon = $engine->closeSession($agent, WorkSessionEndReason::ManualLogout);

        $this->assertNotNull($afternoon);
        $this->assertSame(600, (int) $afternoon->overtime_seconds);

        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-07-07')
            ->first();

        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::Completed, $day->status);
        $this->assertSame(600, (int) $day->overtime_seconds);
        $this->assertNull($day->status_reason);
    }

    public function test_mid_shift_manual_logout_and_evening_login_stays_short_without_overtime(): void
    {
        $agent = $this->createAgent(
            workStart: '10:00:00',
            workEnd: '18:30:00',
        );
        $engine = app(PresenceEngineService::class);

        Carbon::setTestNow(Carbon::parse('2026-07-07 10:00:00', 'Asia/Kolkata'));
        $engine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-07 15:00:00', 'Asia/Kolkata'));
        $morning = $engine->closeSession($agent, WorkSessionEndReason::ManualLogout);
        $this->assertNotNull($morning);
        $this->assertGreaterThanOrEqual(30 * 60, (int) $morning->active_duration_seconds);
        $this->assertSame(0, (int) $morning->overtime_seconds);

        Carbon::setTestNow(Carbon::parse('2026-07-07 20:00:00', 'Asia/Kolkata'));
        $engine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-07 22:00:00', 'Asia/Kolkata'));
        $evening = $engine->closeSession($agent, WorkSessionEndReason::ManualLogout);

        $this->assertNotNull($evening);
        $this->assertSame(0, (int) $evening->overtime_seconds);
        $this->assertGreaterThan(0, (int) $evening->active_duration_seconds);

        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-07-07')
            ->first();

        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::ShortAttendance, $day->status);
        $this->assertSame('short_attendance', $day->status_reason);
        $this->assertSame(0, (int) $day->overtime_seconds);
        $this->assertGreaterThan(30 * 60, (int) $day->active_duration_seconds);
    }

    public function test_seeded_after_hours_overtime_does_not_rescue_an_unfinished_shift(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-07 22:30:00', 'Asia/Kolkata'));

        $agent = $this->createAgent(
            workStart: '10:00:00',
            workEnd: '18:30:00',
        );

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-07-07',
            'login_at' => Carbon::parse('2026-07-07 10:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-07-07 15:00:00', 'Asia/Kolkata'),
            'ended_reason' => WorkSessionEndReason::ManualLogout,
            'active_duration_seconds' => 5 * 3600,
            'session_duration_seconds' => 5 * 3600,
            'overtime_seconds' => 0,
            'on_time_login' => true,
            'is_attributable' => true,
        ]);
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-07-07',
            'login_at' => Carbon::parse('2026-07-07 20:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-07-07 22:00:00', 'Asia/Kolkata'),
            'ended_reason' => WorkSessionEndReason::ManualLogout,
            'active_duration_seconds' => 2 * 3600,
            'session_duration_seconds' => 2 * 3600,
            'overtime_seconds' => 2 * 3600,
            'on_time_login' => false,
            'is_attributable' => true,
        ]);

        $day = app(AttendanceRegisterService::class)->refreshDay(
            user: $agent,
            workDate: Carbon::parse('2026-07-07', 'Asia/Kolkata'),
            referenceAt: now(),
            allowPreShiftSkip: false,
        );

        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::ShortAttendance, $day->status);
        $this->assertSame(0, (int) $day->overtime_seconds);
    }

    public function test_weekly_off_keeps_session_overtime(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-05 18:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgent();

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-07-05',
            'login_at' => Carbon::parse('2026-07-05 10:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-07-05 12:00:00', 'Asia/Kolkata'),
            'ended_reason' => WorkSessionEndReason::ManualLogout,
            'active_duration_seconds' => 7200,
            'session_duration_seconds' => 7200,
            'overtime_seconds' => 3600,
            'on_time_login' => true,
            'is_attributable' => true,
        ]);

        $day = app(AttendanceRegisterService::class)->refreshDay(
            user: $agent,
            workDate: Carbon::parse('2026-07-05', 'Asia/Kolkata'),
            referenceAt: now(),
            allowPreShiftSkip: false,
        );

        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::Extra, $day->status);
        $this->assertSame(3600, (int) $day->overtime_seconds);
    }

    private function assertDurationsStayInsideWallClock(WorkSession $session, Carbon $through): void
    {
        $end = $through->copy();
        $endOfWorkDate = $session->work_date->copy()->endOfDay();

        if ($end->gt($endOfWorkDate)) {
            $end = $endOfWorkDate;
        }

        $wall = max(0, (int) $session->login_at->diffInSeconds($end));
        $active = (int) $session->active_duration_seconds;
        $lunch = (int) $session->lunch_duration_seconds;
        $idle = (int) $session->idle_duration_seconds;
        $break = (int) $session->break_duration_seconds;
        $extra = (int) $session->extra_idle_duration_seconds;

        $this->assertLessThanOrEqual(1800, $lunch);
        $this->assertGreaterThanOrEqual(0, $active);
        $this->assertLessThanOrEqual($wall, $active + $lunch + $idle);
        $this->assertLessThanOrEqual(max(0, (int) $session->break_allowance_seconds), $break);
        $this->assertLessThanOrEqual($idle, $break);
        $this->assertSame(max(0, $idle - $break), $extra);
    }

    private function createAgent(
        string $workStart = '09:00:00',
        string $workEnd = '18:00:00',
    ): User {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        TeamMemberWorkSchedule::query()->create([
            'user_id' => $agent->id,
            'work_start_time' => $workStart,
            'work_end_time' => $workEnd,
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:00:00',
            'short_break_count' => 2,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);

        return $agent->fresh(['workSchedule']);
    }
}
