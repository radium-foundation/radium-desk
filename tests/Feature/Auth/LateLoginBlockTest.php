<?php

namespace Tests\Feature\Auth;

use App\Enums\AttendanceDayStatus;
use App\Enums\CompanyHolidayType;
use App\Enums\LateLoginBlockStatus;
use App\Enums\LateLoginBlockTrigger;
use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkCalendarDayStatus;
use App\Models\CompanyHoliday;
use App\Models\LateLoginUnblock;
use App\Models\LeaveRequest;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkSession;
use App\Notifications\LateLoginGateNotification;
use App\Services\Operations\LateLoginGateService;
use App\Services\Telegram\TelegramBotService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LateLoginBlockTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = '4th late login this month — your next late login over 15 minutes will require Shipra\'s unblock';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:20:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_late_one_through_three_at_20_minutes_logs_in_without_a_block(): void
    {
        $agent = $this->scheduledAgent();

        foreach ([0, 1, 2] as $priorLateDays) {
            $this->resetDay($agent, $priorLateDays);

            $this->login($agent)
                ->assertRedirect(route('dashboard', absolute: false))
                ->assertSessionMissing(LateLoginGateService::WARNING_SESSION_KEY);

            $this->assertAuthenticatedAs($agent);
            $this->assertDatabaseCount('late_login_unblocks', 0);
            $this->assertDatabaseHas('work_sessions', [
                'user_id' => $agent->id,
            ]);
            $this->post(route('logout'));
        }

        Notification::assertNothingSent();
    }

    public function test_fourth_late_login_at_20_minutes_succeeds_and_flashes_the_warning(): void
    {
        $agent = $this->scheduledAgent();
        $shipra = $this->shipra();
        $this->seedPriorLateDays($agent, 3);

        $this->login($agent)
            ->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionHas(LateLoginGateService::WARNING_SESSION_KEY, self::WARNING);

        $this->assertAuthenticatedAs($agent);
        $this->assertDatabaseCount('late_login_unblocks', 0);
        $this->assertDatabaseHas('work_sessions', ['user_id' => $agent->id]);
        Notification::assertSentToTimes($agent, LateLoginGateNotification::class, 1);
        Notification::assertNotSentTo($shipra, LateLoginGateNotification::class);

        $this->post(route('logout'));
        $this->login($agent)->assertRedirect(route('dashboard', absolute: false));
        Notification::assertSentToTimes($agent, LateLoginGateNotification::class, 1);
        Notification::assertNotSentTo($shipra, LateLoginGateNotification::class);
    }

    public function test_fifth_late_login_at_exactly_15_minutes_is_allowed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:15:00', 'Asia/Kolkata'));
        $agent = $this->scheduledAgent();
        $this->seedPriorLateDays($agent, 4);

        $this->login($agent)
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($agent);
        $this->assertDatabaseCount('late_login_unblocks', 0);
        $this->assertSame(1, WorkSession::query()->where('user_id', $agent->id)->count());
    }

    public function test_fifth_late_login_at_16_minutes_blocks_without_a_work_session_and_retries_do_not_renotify(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:16:00', 'Asia/Kolkata'));
        $agent = $this->scheduledAgent();
        $shipra = $this->shipra();
        $superadmin = $this->superadmin();
        $this->seedPriorLateDays($agent, 4);

        $message = 'Your login is paused due to late arrival (16 min after shift start). Please contact Shipra to unlock today\'s shift.';

        $this->login($agent)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => $message]);

        $this->assertGuest();
        $this->assertSame(0, WorkSession::query()->where('user_id', $agent->id)->count());
        $row = LateLoginUnblock::query()->where('user_id', $agent->id)->firstOrFail();
        $this->assertSame('2026-12-09', $row->work_date->toDateString());
        $this->assertSame(LateLoginBlockStatus::Blocked, $row->status);
        $this->assertSame(LateLoginBlockTrigger::RepeatFifthOver15, $row->trigger_type);
        $this->assertSame(16, $row->minutes_late);
        $this->assertSame(5, $row->monthly_late_count);
        $this->assertSame(1, LateLoginUnblock::query()->count());
        Notification::assertSentToTimes($shipra, LateLoginGateNotification::class, 1);
        Notification::assertSentToTimes($superadmin, LateLoginGateNotification::class, 1);

        $notifiedAt = LateLoginUnblock::query()->firstOrFail()->notified_at?->toIso8601String();

        Carbon::setTestNow(Carbon::parse('2026-12-09 09:18:00', 'Asia/Kolkata'));
        $this->login($agent)->assertSessionHasErrors('email');

        $row = LateLoginUnblock::query()->firstOrFail();
        $this->assertSame(1, LateLoginUnblock::query()->count());
        $this->assertSame($notifiedAt, $row->notified_at?->toIso8601String());
        $this->assertSame('2026-12-09 09:18:00', $row->last_attempt_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'));
        $this->assertSame(0, WorkSession::query()->where('user_id', $agent->id)->count());
        Notification::assertSentToTimes($shipra, LateLoginGateNotification::class, 1);
        Notification::assertSentToTimes($superadmin, LateLoginGateNotification::class, 1);
    }

    public function test_first_late_login_at_30_minutes_blocks_as_severe(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:30:00', 'Asia/Kolkata'));
        $agent = $this->scheduledAgent();

        $this->login($agent)->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame(0, WorkSession::query()->where('user_id', $agent->id)->count());
        $this->assertDatabaseHas('late_login_unblocks', [
            'user_id' => $agent->id,
            'trigger_type' => LateLoginBlockTrigger::Severe30->value,
            'minutes_late' => 30,
            'monthly_late_count' => 1,
        ]);
    }

    public function test_approved_half_day_late_arrival_superadmin_and_shipra_are_never_blocked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:40:00', 'Asia/Kolkata'));

        $onLeave = $this->scheduledAgent('leave-agent@example.com');
        LeaveRequest::query()->create([
            'user_id' => $onLeave->id,
            'start_date' => '2026-12-09',
            'end_date' => '2026-12-09',
            'reason' => 'Late arrival exception',
            'duration' => LeaveDuration::HalfDay,
            'status' => LeaveRequestStatus::Approved,
            'is_half_day_exception' => true,
            'policy_metadata' => ['exception_type' => 'late_arrival'],
        ]);

        $superadmin = $this->superadmin();
        $this->schedule($superadmin);
        $shipra = $this->shipra();
        $this->schedule($shipra);

        foreach ([$onLeave, $superadmin, $shipra] as $user) {
            $response = $this->login($user);
            $this->assertAuthenticatedAs($user);
            $location = (string) $response->headers->get('Location');
            $this->assertTrue(
                str_contains($location, '/dashboard') || str_contains($location, '/admin/platform'),
                'Unexpected login redirect: '.$location,
            );
            $this->post(route('logout'));
        }

        $this->assertDatabaseCount('late_login_unblocks', 0);
    }

    public function test_shipra_unblock_allows_same_day_login_records_audit_and_does_not_carry_to_the_next_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:30:00', 'Asia/Kolkata'));
        $agent = $this->scheduledAgent();
        $shipra = $this->shipra();

        $this->login($agent)->assertSessionHasErrors('email');
        $block = LateLoginUnblock::query()->firstOrFail();

        $this->actingAs($shipra)
            ->get(route('workforce-management.late-login-blocks.index'))
            ->assertOk()
            ->assertSee('Late-Login Blocks (Today)', false)
            ->assertSee('Late Agent', false)
            ->assertSee('09:00', false)
            ->assertSee('30+ minutes late', false)
            ->assertSee('Unblock for Today', false);

        $this->actingAs($shipra)
            ->post(route('workforce-management.late-login-blocks.unblock', $block), [
                'unblock_note' => 'Bus delay',
            ])
            ->assertRedirect(route('workforce-management.late-login-blocks.index'));

        $block->refresh();
        $this->assertSame(LateLoginBlockStatus::Unblocked, $block->status);
        $this->assertSame($shipra->id, $block->unblocked_by_user_id);
        $this->assertNotNull($block->unblocked_at);
        $this->assertSame('Bus delay', $block->unblock_note);
        $this->assertDatabaseHas('audit_logs', [
            'event' => LateLoginGateService::AUDIT_UNBLOCKED,
            'user_id' => $shipra->id,
            'auditable_id' => $block->id,
        ]);

        $this->post(route('logout'));
        $this->login($agent)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($agent);
        $this->assertDatabaseHas('work_sessions', [
            'user_id' => $agent->id,
            'on_time_login' => false,
        ]);
        $this->assertSame(LateLoginBlockStatus::Unblocked, $block->fresh()->status);

        $this->post(route('logout'));
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:30:00', 'Asia/Kolkata'));

        $this->login($agent)->assertSessionHasErrors('email');
        $this->assertGuest();
        $yesterday = LateLoginUnblock::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-09')->firstOrFail();
        $today = LateLoginUnblock::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-10')->firstOrFail();
        $this->assertSame(LateLoginBlockStatus::Unblocked, $yesterday->status);
        $this->assertSame(LateLoginBlockStatus::Blocked, $today->status);
        $this->assertSame(LateLoginBlockTrigger::Severe30, $today->trigger_type);
    }

    public function test_agent_cannot_open_or_submit_the_unblock_endpoint(): void
    {
        $agent = $this->scheduledAgent();
        $block = LateLoginUnblock::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-09',
            'status' => LateLoginBlockStatus::Blocked,
            'trigger_type' => LateLoginBlockTrigger::Severe30,
            'minutes_late' => 30,
            'monthly_late_count' => 1,
            'blocked_at' => now(),
        ]);

        $this->actingAs($agent)
            ->get(route('workforce-management.late-login-blocks.index'))
            ->assertForbidden();

        $this->actingAs($agent)
            ->post(route('workforce-management.late-login-blocks.unblock', $block), [
                'unblock_note' => 'nope',
            ])
            ->assertForbidden();

        $this->assertSame(LateLoginBlockStatus::Blocked, $block->fresh()->status);
    }

    public function test_holiday_weekly_off_missing_schedule_and_existing_session_are_not_blocked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:40:00', 'Asia/Kolkata'));

        $holidayAgent = $this->scheduledAgent('holiday@example.com');
        CompanyHoliday::query()->create([
            'holiday_date' => '2026-12-09',
            'name' => 'Founders day',
            'type' => CompanyHolidayType::Company,
        ]);
        $this->login($holidayAgent)->assertRedirect(route('dashboard', absolute: false));
        $this->post(route('logout'));
        CompanyHoliday::query()->delete();

        Carbon::setTestNow(Carbon::parse('2026-12-06 09:40:00', 'Asia/Kolkata'));
        $sundayAgent = $this->scheduledAgent('sunday@example.com');
        $this->login($sundayAgent)->assertRedirect(route('dashboard', absolute: false));
        $this->post(route('logout'));

        Carbon::setTestNow(Carbon::parse('2026-12-09 09:40:00', 'Asia/Kolkata'));
        $unscheduled = User::factory()->create(['is_active' => true]);
        $unscheduled->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->login($unscheduled)->assertRedirect(route('dashboard', absolute: false));
        $this->post(route('logout'));

        $returning = $this->scheduledAgent('returning@example.com');
        WorkSession::query()->create([
            'user_id' => $returning->id,
            'work_date' => '2026-12-09',
            'login_at' => Carbon::parse('2026-12-09 09:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-09 09:10:00', 'Asia/Kolkata'),
            'is_attributable' => true,
            'on_time_login' => true,
        ]);
        $this->login($returning)->assertRedirect(route('dashboard', absolute: false));

        $this->assertDatabaseCount('late_login_unblocks', 0);
    }

    public function test_block_still_holds_when_telegram_delivery_throws(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:30:00', 'Asia/Kolkata'));
        $agent = $this->scheduledAgent();
        $shipra = $this->shipra();
        $shipra->forceFill([
            'telegram_chat_id' => '12345',
            'telegram_notifications_enabled' => true,
        ])->save();

        $this->mock(TelegramBotService::class, function ($mock): void {
            $mock->shouldReceive('sendMessage')->andThrow(new \RuntimeException('telegram down'));
        });

        $this->login($agent)->assertSessionHasErrors('email');

        $this->assertGuest();
        $row = LateLoginUnblock::query()->firstOrFail();
        $this->assertNotNull($row->notified_at);
        $this->assertSame(0, WorkSession::query()->where('user_id', $agent->id)->count());
    }

    public function test_admin_without_unblock_authority_is_blocked_at_30_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:30:00', 'Asia/Kolkata'));
        $admin = User::factory()->create(['is_active' => true, 'email' => 'desk-admin@example.com']);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->schedule($admin);

        $this->login($admin)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('late_login_unblocks', [
            'user_id' => $admin->id,
            'trigger_type' => LateLoginBlockTrigger::Severe30->value,
        ]);
    }

    private function login(User $user): TestResponse
    {
        return $this->from(route('login'))->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
            'desk_device_hint' => 'desktop',
        ]);
    }

    private function scheduledAgent(string $email = 'agent@example.com'): User
    {
        $agent = User::factory()->create([
            'is_active' => true,
            'email' => $email,
            'name' => 'Late Agent',
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->schedule($agent);

        return $agent->fresh();
    }

    private function schedule(User $user): void
    {
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:00:00',
            'short_break_count' => 2,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
            'effective_from' => '2000-01-01',
        ]);
    }

    private function shipra(): User
    {
        $shipra = User::factory()->create([
            'is_active' => true,
            'email' => 'shipra@radiumbox.com',
            'name' => 'Shipra',
        ]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $shipra;
    }

    private function superadmin(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'email' => 'owner@example.com',
            'name' => 'Owner',
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $user;
    }

    private function seedPriorLateDays(User $user, int $count): void
    {
        $dates = ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'];

        foreach (array_slice($dates, 0, $count) as $date) {
            WorkforceAttendanceDay::query()->create([
                'user_id' => $user->id,
                'work_date' => $date,
                'status' => AttendanceDayStatus::Late,
                'calendar_status' => WorkCalendarDayStatus::Working,
                'is_working_day' => true,
                'is_company_holiday' => false,
                'is_on_leave' => false,
                'has_schedule' => true,
                'minutes_late' => 20,
                'on_time_login' => false,
                'session_count' => 1,
                'computed_at' => now(),
                'source_version' => 1,
            ]);
        }
    }

    private function resetDay(User $agent, int $priorLateDays): void
    {
        WorkSession::query()->where('user_id', $agent->id)->delete();
        WorkforceAttendanceDay::query()->where('user_id', $agent->id)->delete();
        LateLoginUnblock::query()->where('user_id', $agent->id)->delete();
        $this->seedPriorLateDays($agent, $priorLateDays);
    }
}
