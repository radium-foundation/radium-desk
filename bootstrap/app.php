<?php

use App\CentralWallet\Infrastructure\Http\Middleware\AssignCentralWalletCorrelationId;
use App\CentralWallet\Infrastructure\Http\Middleware\AuthenticateCentralWalletIntegration;
use App\CentralWallet\Infrastructure\Http\Middleware\EnsureCentralWalletApiEnabled;
use App\CentralWallet\Infrastructure\Jobs\ExpireActiveReservationsJob;
use App\CentralWallet\Infrastructure\Jobs\PurgeExpiredIdempotencyRecordsJob;
use App\CentralWallet\Infrastructure\Jobs\ReconciliationDailyJob;
use App\Enums\QueueWorkerMode;
use App\Http\Middleware\AuthenticateSpokeIntegration;
use App\Http\Middleware\EnforceHumanInactivityTimeout;
use App\Http\Middleware\EnsurePreShipmentCancellationEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsSuperadmin;
use App\Http\Middleware\IsolateShortLinkDomain;
use App\Http\Middleware\MarkSessionStatusProbe;
use App\Http\Middleware\RequirePendingAutoLeaveExplanation;
use App\Http\Middleware\RestrictMobileToLeaveRequests;
use App\Http\Middleware\SetAuthenticatedHtmlCacheControl;
use App\Http\Middleware\ThrottleHardwareDashboardRows;
use App\Http\Middleware\TrackTeamMemberActivity;
use App\Infrastructure\Queue\QueueRouting;
use App\Services\Platform\PlatformHealthCache;
use App\Services\SystemSettingsService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'superadmin' => EnsureUserIsSuperadmin::class,
            'session.probe' => MarkSessionStatusProbe::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'central_wallet.enabled' => EnsureCentralWalletApiEnabled::class,
            'central_wallet.auth' => AuthenticateCentralWalletIntegration::class,
            'central_wallet.correlation' => AssignCentralWalletCorrelationId::class,
            'preship_cancellation.enabled' => EnsurePreShipmentCancellationEnabled::class,
            'spoke.integration' => AuthenticateSpokeIntegration::class,
            'hardware.rows.guard' => ThrottleHardwareDashboardRows::class,
        ]);

        $middleware->prepend(IsolateShortLinkDomain::class);
        $middleware->appendToGroup('web', EnforceHumanInactivityTimeout::class);
        $middleware->appendToGroup('web', TrackTeamMemberActivity::class);
        $middleware->appendToGroup('web', SetAuthenticatedHtmlCacheControl::class);
        $middleware->appendToGroup('web', RequirePendingAutoLeaveExplanation::class);
        $middleware->appendToGroup('web', RestrictMobileToLeaveRequests::class);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Must stay first (no withoutOverlapping). Hostinger cron flock FDs are
        // dropped by bin/schedule-run.sh before PHP starts — see
        // docs/hostinger-scheduler-cron-wrapper.md.
        $schedule->call(function (): void {
            PlatformHealthCache::recordSchedulerHeartbeat();
        })
            ->name('operations:scheduler-heartbeat')
            ->everyMinute();

        // Queue drain: only when QUEUE_WORKER_MODE=scheduler (legacy in-schedule worker).
        // dedicated_cron uses Hostinger Cron #2 — see docs/infrastructure-readiness.md.
        $schedule->command(QueueRouting::scheduledWorkerCommand())
            ->everyMinute()
            ->when(fn (): bool => QueueWorkerMode::fromConfig()->runsViaScheduler())
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_minute', 2)))
            ->appendOutputTo(storage_path('logs/queue-worker.log'));

        // Phase 10: one in-process dispatcher for former every-minute light jobs
        // (automation-pending, ira telegram flush, outbox, presence) — one artisan
        // boot instead of four. Same Artisan commands / services as before.
        $schedule->command('schedule:light-tick')
            ->everyMinute()
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_minute', 2)))
            ->appendOutputTo(storage_path('logs/schedule-light-tick.log'));

        $schedule->command('reminders:dispatch-due')
            ->everyMinute()
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_minute', 2)))
            ->appendOutputTo(storage_path('logs/reminders-dispatch-due.log'));

        // Stagger +4 off :00/:05 pack — same 5-minute cadence (4-59/5 → :04,:09,…).
        $schedule->command('infrastructure:metrics:collect')
            ->cron('4-59/5 * * * *')
            ->when(fn (): bool => (bool) config('infrastructure.metrics_enabled'))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_five_minutes', 5)));

        $schedule->command('service-cases:process-deferred-smart-assignment')
            ->cron(sprintf(
                '*/%d * * * *',
                max(1, (int) config('smart_assignment.deferred.schedule_interval_minutes', 5)),
            ))
            ->when(fn (): bool => (bool) config('smart_assignment.enabled', true)
                && (bool) config('smart_assignment.deferred.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_five_minutes', 5)))
            ->appendOutputTo(storage_path('logs/deferred-smart-assignment.log'));

        // Light tick: drain dirty slices + time fields + Cashfree KPI merge.
        // Full rebuilds are event-driven (dirty Health/Validation/Repair) or
        // the staggered 15-minute --reconcile safety net below.
        $schedule->command('automation:snapshot')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/automation-snapshot.log'));

        // Stagger +9 off :00/:15 pack — same 15-minute cadence (:09,:24,:39,:54).
        $schedule->command('automation:snapshot --reconcile')
            ->cron('9-59/15 * * * *')
            ->withoutOverlapping(20)
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/automation-snapshot.log'));

        $schedule->command('executive:snapshot')
            ->hourly()
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.hourly', 55)))
            ->appendOutputTo(storage_path('logs/executive-snapshot.log'));

        // Phase 10: align with zone TTLs (120–300s); default every 5 minutes.
        // Stagger +1 off clock — same cadence (1-59/5 → :01,:06,:11,…).
        $schedule->command('platform:snapshots:warm')
            ->cron(sprintf(
                '1-59/%d * * * *',
                max(1, (int) config('scheduler.platform_snapshots_warm_interval_minutes', 5)),
            ))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_five_minutes', 5)))
            ->appendOutputTo(storage_path('logs/platform-snapshots-warm.log'));

        // Background is safe when Cron #1 uses bin/schedule-run.sh (drops host
        // flock FDs before PHP). Do not point Hostinger cron at bare php artisan.
        $schedule->command('inbound-email:sync-gmail')
            ->cron(sprintf(
                '*/%d * * * *',
                max(1, (int) config('inbound_email.gmail.schedule_interval_minutes', 2)),
            ))
            ->when(fn (): bool => (bool) config('inbound_email.enabled')
                && (bool) config('inbound_email.gmail.enabled'))
            ->withoutOverlapping(10)
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/inbound-email-gmail-sync.log'));

        $schedule->command('inbound-email:rescue-gmail-spam')
            ->cron('0 9-19 * * *')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('inbound_email.enabled')
                && (bool) config('inbound_email.gmail.enabled')
                && (bool) config('inbound_email.gmail.spam_rescue.enabled'))
            ->withoutOverlapping(10)
            ->appendOutputTo(storage_path('logs/inbound-email-gmail-spam-rescue.log'));

        $schedule->call(function (): void {
            Artisan::call('attendance:reconcile-days', [
                '--from' => now()->subDay()->toDateString(),
                '--to' => now()->toDateString(),
            ]);
        })
            ->name('attendance:reconcile-days-nightly')
            ->dailyAt('01:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/attendance-reconcile.log'));

        $schedule->command('ira:capture-memory-snapshot')
            ->dailyAt('00:05')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-memory-snapshot.log'));

        $schedule->command('performance-intelligence:snapshot')
            ->dailyAt(config('performance_intelligence.snapshot_time', '00:15'))
            ->when(fn (): bool => (bool) config('performance_intelligence.enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/performance-intelligence-snapshot.log'));

        $schedule->command('ira:send-daily-briefing')
            ->dailyAt(config('ira.communication.daily_briefing_time', '08:00'))
            ->when(fn (): bool => (bool) config('ira.communication.daily_briefing_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-daily-briefing.log'));

        // AW- counts are part of ira:send-daily-briefing. The manual command
        // operations:send-aw-order-daily-telegram stays available and is not scheduled.

        $schedule->command('ira:send-ops-digest --period=morning')
            ->dailyAt(config('ira.communication.admin_ops_digest.morning_time', '10:00'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-ops-digest.log'));

        $schedule->command('ira:send-ops-digest --period=evening')
            ->dailyAt(config('ira.communication.admin_ops_digest.evening_time', '20:30'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-ops-digest.log'));

        $schedule->command('ira:send-ready-queue-digest')
            ->everyThirtyMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-ready-queue-digest.log'));

        $schedule->command('workforce:send-short-attendance-evening-review')
            ->dailyAt(config('workforce.short_attendance.evening_review_time', '18:45'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/short-attendance-evening-review.log'));

        $schedule->command('ira:send-owner-intelligence --period=morning')
            ->dailyAt(config('ira.communication.owner_morning_report_time', '10:15'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-owner-intelligence.log'));

        $schedule->command('ira:send-owner-intelligence --period=evening')
            ->dailyAt(config('ira.communication.owner_evening_report_time', '20:00'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-owner-intelligence.log'));

        $schedule->command('ira:send-risk-alerts')
            ->hourly()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ira-risk-alerts.log'));

        // Stagger +3 off :00/:05 pack — same 5-minute cadence (3-59/5 → :03,:08,…).
        $schedule->command('watchdog:send-critical-alerts')
            ->cron(sprintf('3-59/%d * * * *', max(1, (int) config('ira.watchdog.schedule_interval_minutes', 5))))
            ->when(fn (): bool => (bool) config('ira.watchdog.enabled', true))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/watchdog-critical-alerts.log'));

        $ownerWatchdogEnabled = fn (): bool => (bool) config('watchdog.enabled', false);

        foreach (['08:00', '10:00', '12:00', '14:00', '17:00', '20:00'] as $ownerWatchdogAt) {
            $schedule->command('watchdog:check-orders')
                ->dailyAt($ownerWatchdogAt)
                ->timezone('Asia/Kolkata')
                ->when($ownerWatchdogEnabled)
                ->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/watchdog-check-orders.log'));
        }

        $schedule->command('watchdog:check-sites')
            ->everyFifteenMinutes()
            ->when($ownerWatchdogEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/watchdog-check-sites.log'));

        $ownerWatchdogBusinessDays = [1, 2, 3, 4, 5, 6];

        $schedule->command('watchdog:check-channels')
            ->everyFifteenMinutes()
            ->timezone('Asia/Kolkata')
            ->days($ownerWatchdogBusinessDays)
            ->between(
                (string) config('watchdog.business_hours_start', '10:00'),
                (string) config('watchdog.silence_business_hours_end', '19:00'),
            )
            ->when($ownerWatchdogEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/watchdog-check-channels.log'));

        $schedule->command('watchdog:check-pendencies')
            ->everyFifteenMinutes()
            ->timezone('Asia/Kolkata')
            ->days($ownerWatchdogBusinessDays)
            ->between(
                (string) config('watchdog.business_hours_start', '10:00'),
                (string) config('watchdog.pendency_business_hours_end', '19:30'),
            )
            ->when($ownerWatchdogEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/watchdog-check-pendencies.log'));

        $schedule->command('team-telegram:send-daily-briefings')
            ->everyFifteenMinutes()
            ->when(fn (): bool => (bool) config('team_telegram.enabled', true))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/team-telegram-daily-briefings.log'));

        $schedule->command('team-telegram:send-slot-reminders')
            ->hourly()
            ->when(fn (): bool => (bool) config('team_telegram.enabled', true))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/team-telegram-slot-reminders.log'));

        // Stagger +2 off :00/:05 pack — same 5-minute cadence (2-59/5 → :02,:07,…).
        $schedule->command('team-telegram:send-appointment-reminders')
            ->cron(sprintf(
                '2-59/%d * * * *',
                max(1, (int) config('team_telegram.appointment_reminders.schedule_interval_minutes', 5)),
            ))
            ->when(fn (): bool => (bool) config('team_telegram.enabled', true)
                && (bool) config('team_telegram.appointment_reminders.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_five_minutes', 5)))
            ->appendOutputTo(storage_path('logs/team-telegram-appointment-reminders.log'));

        $schedule->command('automation:run')
            ->hourly()
            ->when(fn (): bool => app(SystemSettingsService::class)->getBool('automation.scheduler.enabled', false))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.hourly', 55)))
            ->appendOutputTo(storage_path('logs/automation-scheduler.log'));

        // Registered but inactive while case_auto_close.engine_enabled is false.
        $schedule->command('cases:auto-close-agent-miss')
            ->hourly()
            ->when(fn (): bool => (bool) config('case_auto_close.engine_enabled', false))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.hourly', 55)))
            ->appendOutputTo(storage_path('logs/case-auto-close.log'));

        $agentPerformanceEnabled = fn (): bool => (bool) config('agent_performance_telegram.enabled', false);

        $schedule->command('operations:send-agent-performance-telegram --period=daily')
            ->cron('30 18 * * 1-6')
            ->timezone('Asia/Kolkata')
            ->when($agentPerformanceEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/agent-performance-telegram.log'));

        $schedule->command('operations:send-agent-performance-telegram --period=weekly')
            ->cron('30 9 * * 1')
            ->timezone('Asia/Kolkata')
            ->when($agentPerformanceEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/agent-performance-telegram.log'));

        // Private owner DM of the previous Mon–Sun mobile usage. Monday
        // 09:30 IST, the same clock as the weekly agent-performance report.
        // Different command, mutex, and receipt (weekly_mobile_usage + week
        // start). It never posts to the team group.
        $schedule->command('operations:send-weekly-mobile-usage-telegram')
            ->cron('30 9 * * 1')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/weekly-mobile-usage-telegram.log'));

        $schedule->command('operations:send-agent-performance-telegram --period=monthly')
            ->cron('0 10 1 * *')
            ->timezone('Asia/Kolkata')
            ->when($agentPerformanceEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/agent-performance-telegram.log'));

        $schedule->command('operations:send-agent-performance-telegram --period=fy')
            ->cron('15 10 1 4 *')
            ->timezone('Asia/Kolkata')
            ->when($agentPerformanceEnabled)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/agent-performance-telegram.log'));

        // Daily approved-leave notice is 09:50 IST Monday–Saturday, ten minutes
        // before the usual 10:00 shift. Weekly agent performance is Monday
        // 09:30. These are separate commands with separate withoutOverlapping
        // mutexes and separate receipt keys. One cannot suppress or duplicate
        // the other. When both flags are on, Monday can send both messages
        // to the same group, twenty minutes apart.
        $schedule->command('operations:send-daily-leave-telegram')
            ->cron('50 9 * * 1-6')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('team_telegram_broadcasts.leave_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/team-leave-telegram.log'));

        $schedule->command('operations:send-birthday-telegram')
            ->cron('0 0 * * *')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('team_telegram_broadcasts.birthday_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/team-birthday-telegram.log'));

        // Every five minutes through the morning shift window (and later shifts)
        // so the escalating grace steps are caught: shift start +35, +25, +15,
        // then +5 minutes. The command string is its own mutex.
        $schedule->command('operations:send-shift-no-login-telegram')
            ->cron('*/5 * * * *')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('team_telegram_broadcasts.no_login_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/team-no-login-telegram.log'));

        // Hourly at :00 from 09:00 through 20:00 IST. One mutex, separate from
        // the role-based ACPL hook that still fires on a live wallet read.
        $schedule->command('operations:check-low-wallet-balances')
            ->cron('0 9-20 * * *')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('wallet_alerts.enabled', true))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/wallet-low-balance-alerts.log'));

        // Refresh mapped radiumbox_com snapshots inside the 1800s stale window.
        // :02/:12/:22/:32/:42/:52 avoids the :00 pack. One missed tick still
        // leaves about 20 minutes before fail-closed enforcement.
        $schedule->command('radiumbox:backfill-catalog-availability')
            ->cron('2-59/10 * * * *')
            ->when(fn (): bool => (bool) config('radiumbox.availability_sync.enabled'))
            ->withoutOverlapping(15)
            ->appendOutputTo(storage_path('logs/radiumbox-availability-refresh.log'));

        $schedule->command('radiumbox:prune-availability-sync-logs')
            ->dailyAt('03:40')
            ->when(fn (): bool => (bool) config('radiumbox.availability_sync.enabled'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/radiumbox-availability-refresh.log'));

        // Keep on :00/:15/:30/:45 — anchor for recovery pack stagger.
        $schedule->command('radiumbox:recover-sync')
            ->cron(sprintf('*/%d * * * *', max(1, (int) config('radiumbox.recovery.schedule_interval_minutes', 15))))
            ->when(fn (): bool => (bool) config('radiumbox.recovery.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->appendOutputTo(storage_path('logs/radiumbox-recovery.log'));

        // Stagger +3 off recover-sync — paid hardware missing commerce handoff.
        $schedule->command('radiumbox:reconcile-handoff')
            ->cron(sprintf('3-59/%d * * * *', max(1, (int) config('radiumbox.handoff_reconciliation.schedule_interval_minutes', 15))))
            ->when(fn (): bool => (bool) config('radiumbox.handoff_reconciliation.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->appendOutputTo(storage_path('logs/radiumbox-reconcile-handoff.log'));

        // Stagger +7 off handoff reconcile — paid RBP commerce missing hardware fulfilment (read-only).
        $schedule->command('desk:monitor-rbp-hardware-fulfilment-gaps')
            ->cron(sprintf(
                '7-59/%d * * * *',
                max(1, (int) config('hardware_fulfilment.rbp_gap_monitor.schedule_interval_minutes', 15)),
            ))
            ->when(fn (): bool => (bool) config('hardware_fulfilment.rbp_gap_monitor.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->appendOutputTo(storage_path('logs/rbp-hardware-fulfilment-gap-monitor.log'));

        // Stagger +5 off recover-sync — same 15-minute cadence (:05,:20,:35,:50).
        $schedule->command('missing-serial:process')
            ->cron(sprintf('5-59/%d * * * *', max(1, (int) config('missing_serial.schedule_interval_minutes', 15))))
            ->when(fn (): bool => (bool) config('missing_serial.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/missing-serial-automation.log'));

        // Stagger +11 off missing-serial — same 15-minute cadence (:11,:26,:41,:56).
        $schedule->command('desk:reconcile-service-statutory-invoices')
            ->cron(sprintf(
                '11-59/%d * * * *',
                max(5, (int) config('service_statutory_invoice.reconciliation.schedule_interval_minutes', 15)),
            ))
            ->when(fn (): bool => (bool) config('service_statutory_invoice.reconciliation.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/service-statutory-invoice-reconciliation.log'));

        // Stagger +7 off recover-sync — business hours every N minutes; off-hours hourly at :07 IST.
        $autoRecoverEnabled = fn (): bool => (bool) config('cashfree.auto_recover.enabled', true);
        $autoRecoverTimezone = (string) config('cashfree.auto_recover.timezone', 'Asia/Kolkata');
        $autoRecoverIntervalMinutes = max(1, (int) config('cashfree.auto_recover.schedule_interval_minutes', 10));
        $autoRecoverBusinessStart = max(0, min(23, (int) config('cashfree.auto_recover.business_hours_start', 8)));
        $autoRecoverBusinessEnd = max($autoRecoverBusinessStart + 1, min(24, (int) config('cashfree.auto_recover.business_hours_end', 19)));
        $autoRecoverOffHoursMinute = max(0, min(59, (int) config('cashfree.auto_recover.off_hours_minute', 7)));
        $autoRecoverBusinessHoursField = sprintf('%d-%d', $autoRecoverBusinessStart, $autoRecoverBusinessEnd - 1);
        $autoRecoverOffHoursField = sprintf('%d-23,0-%d', $autoRecoverBusinessEnd, max(0, $autoRecoverBusinessStart - 1));

        $schedule->command('cashfree:auto-recover-missing')
            ->name('cashfree:auto-recover-missing:business-hours')
            ->cron(sprintf(
                '%d-59/%d %s * * *',
                $autoRecoverOffHoursMinute,
                $autoRecoverIntervalMinutes,
                $autoRecoverBusinessHoursField,
            ))
            ->timezone($autoRecoverTimezone)
            ->when($autoRecoverEnabled)
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->appendOutputTo(storage_path('logs/cashfree-auto-recover.log'));

        $schedule->command('cashfree:auto-recover-missing')
            ->name('cashfree:auto-recover-missing:off-hours')
            ->cron(sprintf('%d %s * * *', $autoRecoverOffHoursMinute, $autoRecoverOffHoursField))
            ->timezone($autoRecoverTimezone)
            ->when($autoRecoverEnabled)
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.hourly', 55)))
            ->appendOutputTo(storage_path('logs/cashfree-auto-recover.log'));

        // Stagger +13 off recover-sync — same 15-minute cadence (:13,:28,:43,:58).
        // Flag default off. The command also no-ops when disabled.
        $schedule->command('cashfree:auto-heal-missing-webhooks')
            ->cron(sprintf(
                '13-59/%d * * * *',
                max(1, (int) config('cashfree.auto_heal_missing_webhooks.schedule_interval_minutes', 15)),
            ))
            ->when(fn (): bool => (bool) config('cashfree.auto_heal_missing_webhooks.enabled', false))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_fifteen_minutes', 15)))
            ->appendOutputTo(storage_path('logs/cashfree-auto-heal-missing-webhooks.log'));

        $schedule->command(
            'cashfree:reconcile-legacy-payments',
            array_filter([
                '--limit' => max(1, (int) config('cashfree.legacy_payment_reconciliation.schedule_max_per_run', 10)),
                '--execute' => filter_var(
                    config('cashfree.legacy_payment_reconciliation.execution_enabled', false),
                    FILTER_VALIDATE_BOOLEAN,
                ) ?: null,
            ]),
        )
            ->cron(sprintf(
                '3-59/%d * * * *',
                max(1, (int) config('cashfree.legacy_payment_reconciliation.schedule_interval_minutes', 5)),
            ))
            ->when(fn (): bool => filter_var(
                config('cashfree.legacy_payment_reconciliation.enabled', false),
                FILTER_VALIDATE_BOOLEAN,
            ))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.every_five_minutes', 5)))
            ->appendOutputTo(storage_path('logs/cashfree-legacy-payment-reconciliation.log'));

        // Legacy backfill remains available for manual/admin use.
        // $schedule->command('radiumbox:backfill-orders --limit=50')
        //     ->hourly()
        //     ->withoutOverlapping()
        //     ->appendOutputTo(storage_path('logs/radiumbox-backfill.log'));

        $schedule->command('desk:prune-operational-logs')
            ->dailyAt('00:00')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('log_pruning.enabled', true))
            ->withoutOverlapping(60)
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/desk-prune-operational-logs.log'));

        $schedule->command('ca-monthly-report:prune-exports --execute')
            ->dailyAt('03:30')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ca-monthly-report-prune-exports.log'));

        $schedule->command('whatsapp-cloud:prune-expired-media')
            ->dailyAt('03:30')
            ->when(fn (): bool => (bool) config('whatsapp_cloud.enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/whatsapp-cloud-prune-expired-media.log'));

        $schedule->job(new ReconciliationDailyJob)
            ->dailyAt((string) config('central_wallet.reconciliation.daily_schedule', '02:30'))
            ->when(fn (): bool => (bool) config('central_wallet.reconciliation.enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/central-wallet-reconciliation.log'));

        $schedule->job(new PurgeExpiredIdempotencyRecordsJob)
            ->dailyAt('03:00')
            ->when(fn (): bool => (bool) config('central_wallet.enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/central-wallet-idempotency-purge.log'));

        $schedule->job(new ExpireActiveReservationsJob)
            ->cron((string) config('central_wallet.reservations.expiry_schedule', '*/15 * * * *'))
            ->when(fn (): bool => (bool) config('central_wallet.enabled', false)
                && (bool) config('central_wallet.reservations.enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/central-wallet-reservation-expiry.log'));

        $schedule->command('dashboard-oem-handoff:prune-sessions --execute')
            ->dailyAt('04:10')
            ->when(fn (): bool => (bool) config('dashboard_oem_handoff.prune_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/dashboard-oem-handoff-prune-sessions.log'));

        $schedule->command('desk:sync-shipment-tracking')
            ->cron(sprintf(
                '0 */%d * * *',
                max(1, (int) config('hardware_shipment_tracking.schedule_interval_hours', 2)),
            ))
            ->when(fn (): bool => (bool) config('hardware_shipment_tracking.enabled', true))
            ->withoutOverlapping(max(1, (int) config('scheduler.overlap_minutes.hourly', 55)))
            ->appendOutputTo(storage_path('logs/shipment-tracking-sync.log'));

        $schedule->command('todos:send-digests')
            ->cron('0 10,16 * * *')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('todos.digest_enabled', false)
                && (bool) config('todos.telegram_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/todos-send-digests.log'));

        $schedule->command('todos:check-escalations')
            ->cron('0,30 10-19 * * *')
            ->timezone('Asia/Kolkata')
            ->when(fn (): bool => (bool) config('todos.escalation_enabled', false))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/todos-check-escalations.log'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || ($request->is('service-requests/quick') && ($request->expectsJson() || $request->ajax()))
                || ($request->is('pos/counter', 'pos/products/search', 'pos/serials/search', 'pos/customers/lookup')
                    && ($request->expectsJson() || $request->ajax()))
                || ($request->is('inventory/hardware-fulfilments/*')
                    && ($request->expectsJson() || $request->ajax()))
                || ($request->routeIs(
                    'orders.pre-shipment-cancellations.store',
                    'orders.pre-shipment-cancellations.preflight',
                ) && ($request->expectsJson() || $request->ajax()))
                || ($request->is('upi/payment-requests*')
                    && ($request->expectsJson() || $request->ajax()))
                || $request->is('dashboard/service-cases/*/oem-handoff/*'),
        );
    })->create();
