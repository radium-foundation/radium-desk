<?php

namespace Tests\Feature;

use App\Data\Operations\IraCommunicationInput;
use App\Data\Operations\ProductionCriticalAlert;
use App\Enums\AutomationExecutionStatus;
use App\Enums\AutomationPolicyActionType;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IraNotificationStatus;
use App\Enums\IraNotificationType;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Enums\TeamBroadcastAudience;
use App\Enums\WaitingReason;
use App\Models\AutomationExecution;
use App\Models\CashfreeWebhookLog;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\IraNotification;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\Operations\IraCommunicationService;
use App\Services\Operations\ProductionWatchdogService;
use App\Services\Operations\TeamTelegramBroadcastService;
use App\Services\Platform\Health\PlatformHealthSnapshotService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductionWatchdogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        config([
            'services.telegram.bot_token' => 'test-bot-token',
            'ira.communication.cooldown_minutes' => 60,
            'ira.watchdog.automation_failure_threshold' => 2,
            'app.url' => 'http://localhost',
            // These cases lock the legacy dead-letter identity (every uuid).
            // Production default is hygiene on; the off path stays explicit.
            'ira.watchdog.dead_letter_hygiene_enabled' => false,
        ]);

        $this->enableTelegramNotifications();
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }

    public function test_watchdog_ignores_skipped_enquiry_spam_automation_blocks(): void
    {
        Http::fake([
            'localhost/*' => Http::response('OK', 200),
        ]);

        $this->createSkippedEnquirySpamAutomationExecutions(3);

        $alerts = app(ProductionWatchdogService::class)->collectCriticalAlerts();

        $automationAlerts = array_values(array_filter(
            $alerts,
            fn ($alert) => $alert->key === 'automation:failures',
        ));

        $this->assertSame([], $automationAlerts);
    }

    public function test_watchdog_sends_critical_automation_alert_to_superadmin(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 77],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        $owner = $this->createOwnerWithTelegram('811111111');

        $this->createFailedAutomationExecutions(2);

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();

        $this->assertDatabaseHas('ira_notifications', [
            'user_id' => $owner->id,
            'notification_type' => IraNotificationType::CriticalSystemAlert->value,
            'status' => IraNotificationStatus::Sent->value,
        ]);

        $this->assertGreaterThanOrEqual(1, IraNotification::query()
            ->where('notification_type', IraNotificationType::CriticalSystemAlert->value)
            ->where('status', IraNotificationStatus::Sent->value)
            ->count());
    }

    public function test_critical_alert_fingerprint_suppresses_unchanged_repeats(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 78],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        $this->createOwnerWithTelegram('822222222');

        $this->createFailedAutomationExecutions(2);

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $sentAfterFirst = IraNotification::query()
            ->where('status', IraNotificationStatus::Sent->value)
            ->count();

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $sentAfterSecond = IraNotification::query()
            ->where('status', IraNotificationStatus::Sent->value)
            ->count();

        $this->assertSame($sentAfterFirst, $sentAfterSecond);
        $this->assertGreaterThanOrEqual(1, $sentAfterFirst);
    }

    public function test_team_broadcast_sends_announcement_to_selected_members(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 79],
            ], 200),
        ]);

        $superadmin = $this->createOwnerWithTelegram('833333333', 'Super Admin');
        $agent = User::factory()->create([
            'telegram_chat_id' => '844444444',
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $result = app(TeamTelegramBroadcastService::class)->broadcast(
            sender: $superadmin,
            message: 'Emergency maintenance tonight at 11 PM.',
            audience: TeamBroadcastAudience::Selected,
            selectedUserIds: [$agent->id],
            subject: 'Maintenance Notice',
        );

        $this->assertSame(1, $result['recipients']);
        $this->assertSame(1, $result['sent']);

        $this->assertDatabaseHas('ira_notifications', [
            'user_id' => $agent->id,
            'notification_type' => IraNotificationType::TeamAnnouncement->value,
            'status' => IraNotificationStatus::Sent->value,
        ]);
    }

    public function test_watchdog_does_not_alert_on_radiumbox_idle_state(): void
    {
        Http::fake([
            'localhost/*' => Http::response('OK', 200),
        ]);

        config([
            'radiumbox.enabled' => true,
            'ira.watchdog.radiumbox_min_success_rate' => 80,
        ]);

        Cache::forget('operations:radiumbox-health');

        $alerts = app(ProductionWatchdogService::class)->collectCriticalAlerts();

        $radiumBoxAlerts = array_values(array_filter(
            $alerts,
            fn ($alert) => str_starts_with($alert->key, 'radiumbox:'),
        ));

        $this->assertSame([], $radiumBoxAlerts);
    }

    public function test_watchdog_alerts_on_radiumbox_failed_syncs(): void
    {
        Http::fake([
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['radiumbox.enabled' => true]);

        $actor = User::factory()->create();

        Order::query()->create([
            'order_id' => 'RD-WATCHDOG-RB-FAILED',
            'customer_name' => 'Test Customer',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
            'radiumbox_sync_status' => RadiumBoxEnrichmentSyncStatus::Failed,
        ]);

        Cache::forget('operations:radiumbox-health');

        $alerts = app(ProductionWatchdogService::class)->collectCriticalAlerts();

        $radiumBoxAlerts = array_values(array_filter(
            $alerts,
            fn ($alert) => str_starts_with($alert->key, 'radiumbox:'),
        ));

        $this->assertCount(1, $radiumBoxAlerts);
        $this->assertSame('radiumbox:sync_failures', $radiumBoxAlerts[0]->key);
        $this->assertSame(1, $radiumBoxAlerts[0]->affectedCount);
    }

    public function test_watchdog_alerts_on_radiumbox_degraded_success_rate_with_activity(): void
    {
        Http::fake([
            'localhost/*' => Http::response('OK', 200),
        ]);

        config([
            'radiumbox.enabled' => true,
            'ira.watchdog.radiumbox_min_success_rate' => 80,
        ]);

        Cache::put(
            'infrastructure:integration:radiumbox:stats:'.now()->format('Y-m-d'),
            [
                'attempts' => 10,
                'successes' => 2,
                'failures' => 8,
                'manual_retries' => 0,
                'scheduler_recoveries' => 0,
            ],
            now()->endOfDay(),
        );
        Cache::forget('operations:radiumbox-health');

        $alerts = app(ProductionWatchdogService::class)->collectCriticalAlerts();

        $radiumBoxAlerts = array_values(array_filter(
            $alerts,
            fn ($alert) => str_starts_with($alert->key, 'radiumbox:'),
        ));

        $this->assertCount(1, $radiumBoxAlerts);
        $this->assertSame('radiumbox:degraded', $radiumBoxAlerts[0]->key);
        $this->assertStringContainsString('20.0%', $radiumBoxAlerts[0]->message);
    }

    public function test_watchdog_records_uptime_probe(): void
    {
        $date = now()->toDateString();
        Cache::put('watchdog:uptime:'.$date, [
            'total' => 10,
            'degraded' => 2,
            'incidents' => 1,
            'last_healthy' => true,
        ], now()->addDay());

        $summary = app(ProductionWatchdogService::class)->todayUptimeSummary();

        $this->assertSame(10, $summary['total_checks']);
        $this->assertSame(80.0, $summary['uptime_percent']);
        $this->assertSame(1, $summary['downtime_incidents']);
    }

    public function test_critical_alert_message_includes_affected_count(): void
    {
        Http::fake();

        $owner = $this->createOwnerWithTelegram('855555555');

        $results = app(IraCommunicationService::class)->dispatch(new IraCommunicationInput(
            event: IraNotificationType::CriticalSystemAlert,
            context: [
                'label' => 'Queue',
                'message' => '3 failed job(s) in dead-letter queue.',
                'affected_count' => 3,
                'dedupe_key' => 'watchdog:queue:dead_letter',
            ],
        ));

        $this->assertCount(1, $results);
        $this->assertStringContainsString('Affected: 3', $results[0]->message);
        $this->assertSame($owner->id, $results[0]->user_id);
    }

    public function test_two_failed_jobs_produce_one_canonical_queue_alert(): void
    {
        Http::fake([
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
        $this->insertFailedJob('bbbbbbbb-2222-2222-2222-222222222222');
        $this->insertFailedJob('aaaaaaaa-1111-1111-1111-111111111111');

        $alerts = $this->queueDeadLetterAlerts();

        $this->assertCount(1, $alerts);
        $this->assertSame('queue:dead_letter', $alerts[0]->key);
        $this->assertSame(
            'Queue worker (dedicated_cron): 2 failed job(s) in the dead-letter queue.',
            $alerts[0]->message,
        );
        $this->assertSame(2, $alerts[0]->affectedCount);
        $this->assertSame(
            'aaaaaaaa-1111-1111-1111-111111111111,bbbbbbbb-2222-2222-2222-222222222222',
            $alerts[0]->incidentIdentity,
        );
    }

    public function test_snapshot_and_legacy_paths_produce_the_same_dead_letter_alert(): void
    {
        Http::fake([
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
        $this->insertFailedJob('aaaaaaaa-1111-1111-1111-111111111111');
        $this->insertFailedJob('bbbbbbbb-2222-2222-2222-222222222222');

        app(PlatformHealthSnapshotService::class)->probe();
        $snapshotAlert = $this->queueDeadLetterAlerts()[0] ?? null;

        Cache::forget(PlatformHealthSnapshotService::CACHE_KEY);
        $legacyAlert = $this->queueDeadLetterAlerts()[0] ?? null;

        $this->assertNotNull($snapshotAlert);
        $this->assertNotNull($legacyAlert);
        $this->assertSame($snapshotAlert->message, $legacyAlert->message);
        $this->assertSame($snapshotAlert->affectedCount, $legacyAlert->affectedCount);
        $this->assertSame($snapshotAlert->fingerprint(), $legacyAlert->fingerprint());
        $this->assertSame(2, $snapshotAlert->affectedCount);
        $this->assertStringContainsString('in the dead-letter queue.', $snapshotAlert->message);
    }

    public function test_dead_letter_telegram_sends_once_and_survives_cache_flush(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 90],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
        $this->createOwnerWithTelegram('866666666');
        $this->insertFailedJob('aaaaaaaa-1111-1111-1111-111111111111');
        $this->insertFailedJob('bbbbbbbb-2222-2222-2222-222222222222');

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());

        Cache::flush();

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());
    }

    public function test_adding_a_third_failed_job_uuid_sends_one_new_alert(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 91],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
        $this->createOwnerWithTelegram('877777777');
        $this->insertFailedJob('aaaaaaaa-1111-1111-1111-111111111111');
        $this->insertFailedJob('bbbbbbbb-2222-2222-2222-222222222222');

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());

        $this->insertFailedJob('cccccccc-3333-3333-3333-333333333333');

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(2, $this->sentQueueAlertCount());
        $this->assertStringContainsString(
            '3 failed job(s) in the dead-letter queue.',
            (string) IraNotification::query()->orderByDesc('id')->value('message'),
        );
    }

    public function test_removing_all_failed_jobs_resolves_and_a_later_uuid_alerts_again(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 92],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
        $this->createOwnerWithTelegram('888888888');
        $this->insertFailedJob('aaaaaaaa-1111-1111-1111-111111111111');
        $this->insertFailedJob('bbbbbbbb-2222-2222-2222-222222222222');

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());

        DB::table('failed_jobs')->delete();

        $this->assertSame([], $this->queueDeadLetterAlerts());
        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());

        $this->insertFailedJob('dddddddd-4444-4444-4444-444444444444');

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(2, $this->sentQueueAlertCount());
    }

    public function test_stale_healthy_snapshot_does_not_clear_live_dead_letter(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 93],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        config(['infrastructure.queue_worker_mode' => 'dedicated_cron']);
        $this->createOwnerWithTelegram('899999999');
        $this->insertFailedJob('aaaaaaaa-1111-1111-1111-111111111111');

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());

        $snapshot = app(PlatformHealthSnapshotService::class)->probe();
        $payload = $snapshot->toArray();
        foreach ($payload['components'] as &$component) {
            if (($component['key'] ?? '') !== 'queue') {
                continue;
            }

            $component['status'] = 'healthy';
            $component['detail'] = 'Queue worker (dedicated_cron) is healthy.';
            $component['metrics']['failed_jobs'] = 0;
        }
        unset($component);
        Cache::put(PlatformHealthSnapshotService::CACHE_KEY, $payload, now()->addMinutes(5));

        $this->assertCount(1, $this->queueDeadLetterAlerts());
        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->assertSame(1, $this->sentQueueAlertCount());
    }

    public function test_same_tick_cashfree_alerts_send_one_telegram_message(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 11995],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        config([
            'ira.watchdog.cashfree_grace_minutes' => 10,
            'backup.watchdog.enabled' => false,
            'cashfree.watchdog_commerce_missing_order.enabled' => false,
        ]);

        $this->createOwnerWithTelegram('811995111');
        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11995',
            '59000011995',
            now()->subMinutes(11),
        );

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();

        Http::assertSentCount(1);

        $sent = IraNotification::query()
            ->where('notification_type', IraNotificationType::CriticalSystemAlert->value)
            ->where('status', IraNotificationStatus::Sent->value)
            ->get();

        $this->assertCount(1, $sent);

        $message = (string) $sent->first()->message;
        $this->assertSame(
            implode("\n", [
                '🚨 Critical Alerts (2)',
                '',
                '• Cashfree: 1 paid payment(s) have no matching Desk order. (Orders: RDS11995)',
                '• Cashfree: 1 actionable Cashfree webhook failure(s) require recovery.',
            ]),
            $message,
        );
        $this->assertLessThanOrEqual(3800, mb_strlen($message));
    }

    public function test_cashfree_alert_fingerprints_stay_independent_across_ticks(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 11996],
            ], 200),
            'localhost/*' => Http::response('OK', 200),
        ]);

        config([
            'ira.watchdog.cashfree_grace_minutes' => 10,
            'backup.watchdog.enabled' => false,
            'cashfree.watchdog_commerce_missing_order.enabled' => false,
        ]);

        $this->createOwnerWithTelegram('811995222');
        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11995',
            '59000011995',
            now()->subMinutes(11),
        );

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();
        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();

        $this->assertSame(1, $this->sentCriticalAlertCount());

        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11996',
            '59000011996',
            now()->subMinutes(11),
            CashfreeWebhookLog::STATUS_RECEIVED,
        );

        $this->artisan('watchdog:send-critical-alerts')->assertSuccessful();

        $this->assertSame(2, $this->sentCriticalAlertCount());
        Http::assertSentCount(2);

        $latest = (string) IraNotification::query()->orderByDesc('id')->value('message');
        $this->assertStringContainsString('🚨 Critical Alert', $latest);
        $this->assertStringNotContainsString('Critical Alerts (', $latest);
        $this->assertStringContainsString('2 paid payment(s) have no matching Desk order.', $latest);
        $this->assertStringNotContainsString('webhook failure', $latest);
    }

    public function test_cashfree_grace_window_ignores_a_three_minute_old_payment(): void
    {
        config([
            'ira.watchdog.cashfree_grace_minutes' => 10,
            'backup.watchdog.enabled' => false,
            'cashfree.watchdog_commerce_missing_order.enabled' => false,
        ]);

        $this->assertSame(10, (int) config('ira.watchdog.cashfree_grace_minutes'));

        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11995',
            '59000011995',
            now()->subMinutes(3),
        );

        $this->assertSame([], $this->cashfreeWatchdogAlertKeys());
    }

    public function test_cashfree_grace_window_alerts_an_eleven_minute_old_payment(): void
    {
        config([
            'ira.watchdog.cashfree_grace_minutes' => 10,
            'backup.watchdog.enabled' => false,
            'cashfree.watchdog_commerce_missing_order.enabled' => false,
        ]);

        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11995',
            '59000011995',
            now()->subMinutes(3),
        );
        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11996',
            '59000011996',
            now()->subMinutes(11),
        );

        $alerts = $this->cashfreeWatchdogAlerts();
        $missing = $alerts['cashfree:paid_missing_order'] ?? null;
        $failed = $alerts['cashfree:webhook_failures'] ?? null;

        $this->assertNotNull($missing);
        $this->assertSame(1, $missing->affectedCount);
        $this->assertSame(['RDS11996'], $missing->orderIds);
        $this->assertNotNull($failed);
        $this->assertSame(1, $failed->affectedCount);
    }

    public function test_cashfree_grace_zero_alerts_a_recent_payment_immediately(): void
    {
        config([
            'ira.watchdog.cashfree_grace_minutes' => 0,
            'backup.watchdog.enabled' => false,
            'cashfree.watchdog_commerce_missing_order.enabled' => false,
        ]);

        $this->createCashfreePaidWebhookWithoutDeskOrder(
            'RDS11995',
            '59000011995',
            now()->subMinutes(3),
        );

        $alerts = $this->cashfreeWatchdogAlerts();

        $this->assertSame(1, $alerts['cashfree:paid_missing_order']->affectedCount ?? null);
        $this->assertSame(['RDS11995'], $alerts['cashfree:paid_missing_order']->orderIds ?? null);
        $this->assertSame(1, $alerts['cashfree:webhook_failures']->affectedCount ?? null);
    }

    public function test_bundled_critical_alert_message_stays_within_telegram_limit(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 11997],
            ], 200),
        ]);

        $this->createOwnerWithTelegram('811995333');

        $bundled = [];

        for ($index = 0; $index < 40; $index++) {
            $bundled[] = [
                'label' => 'Cashfree',
                'message' => str_repeat('paid payment missing desk order. ', 12),
                'affected_count' => 6,
                'order_ids' => [
                    'RDS'.$index,
                    'RDSX'.$index,
                    'RDSY'.$index,
                    'RDSZ'.$index,
                    'RDSW'.$index,
                    'EXTRA'.$index,
                ],
            ];
        }

        $results = app(IraCommunicationService::class)->dispatch(new IraCommunicationInput(
            event: IraNotificationType::CriticalSystemAlert,
            context: [
                'label' => 'System',
                'message' => '40 critical alert(s) require attention.',
                'bundled_alerts' => $bundled,
                'dedupe_key' => 'watchdog:bundle:test',
            ],
        ));

        $this->assertCount(1, $results);
        $message = $results[0]->message;
        $this->assertLessThanOrEqual(3800, mb_strlen($message));
        $this->assertStringStartsWith('🚨 Critical Alerts (40)', $message);
        $this->assertStringContainsString('more', $message);
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function queueDeadLetterAlerts(): array
    {
        return array_values(array_filter(
            app(ProductionWatchdogService::class)->collectCriticalAlerts(),
            fn ($alert) => $alert->key === 'queue:dead_letter',
        ));
    }

    private function sentQueueAlertCount(): int
    {
        return IraNotification::query()
            ->where('notification_type', IraNotificationType::CriticalSystemAlert->value)
            ->where('status', IraNotificationStatus::Sent->value)
            ->where('message', 'like', '%dead-letter queue%')
            ->count();
    }

    private function insertFailedJob(string $uuid): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'critical',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\RadiumBoxOrderEnrichmentJob',
                'uuid' => $uuid,
            ], JSON_THROW_ON_ERROR),
            'exception' => 'TimeoutExceededException',
            'failed_at' => now(),
        ]);
    }

    private function createSkippedEnquirySpamAutomationExecutions(int $count): void
    {
        $actor = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-WATCHDOG-SKIP-'.uniqid(),
            'customer_name' => 'Test Customer',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Watchdog skipped block test case',
            'description' => 'Test case.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
        ]);
        $waitingState = IncidentWaitingState::query()->create([
            'incident_id' => $incident->id,
            'waiting_reason' => WaitingReason::SerialNumber,
            'started_at' => now()->subHour(),
            'sla_paused' => true,
            'reminder_policy_key' => 'request_serial',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        for ($index = 0; $index < $count; $index++) {
            AutomationExecution::query()->create([
                'waiting_state_id' => $waitingState->id,
                'policy_key' => 'request_serial',
                'schedule_step' => $index + 1,
                'action_type' => AutomationPolicyActionType::WhatsAppTemplate,
                'action_key' => 'request_serial_number',
                'channel' => 'whatsapp',
                'status' => AutomationExecutionStatus::Skipped,
                'idempotency_key' => 'watchdog.skipped.test.'.$index.'.'.uniqid(),
                'error_message' => 'Automated customer notification blocked for enquiry/spam case.',
                'started_at' => now(),
                'completed_at' => now(),
            ]);
        }
    }

    private function createFailedAutomationExecutions(int $count): void
    {
        $actor = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-WATCHDOG-'.uniqid(),
            'customer_name' => 'Test Customer',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Watchdog test case',
            'description' => 'Test case.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
        ]);
        $waitingState = IncidentWaitingState::query()->create([
            'incident_id' => $incident->id,
            'waiting_reason' => WaitingReason::SerialNumber,
            'started_at' => now()->subHour(),
            'sla_paused' => true,
            'reminder_policy_key' => 'request_serial',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        for ($index = 0; $index < $count; $index++) {
            AutomationExecution::query()->create([
                'waiting_state_id' => $waitingState->id,
                'policy_key' => 'request_serial',
                'schedule_step' => $index + 1,
                'action_type' => AutomationPolicyActionType::WhatsAppTemplate,
                'action_key' => 'request_serial_number',
                'channel' => 'whatsapp',
                'status' => AutomationExecutionStatus::Failed,
                'idempotency_key' => 'watchdog.test.'.$index.'.'.uniqid(),
                'error_message' => 'Automation failed in test.',
                'started_at' => now(),
                'completed_at' => now(),
            ]);
        }
    }

    private function createOwnerWithTelegram(string $chatId, string $name = 'Owner User'): User
    {
        $owner = User::factory()->create([
            'name' => $name,
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $owner->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $owner;
    }

    private function sentCriticalAlertCount(): int
    {
        return IraNotification::query()
            ->where('notification_type', IraNotificationType::CriticalSystemAlert->value)
            ->where('status', IraNotificationStatus::Sent->value)
            ->count();
    }

    /**
     * @return array<string, ProductionCriticalAlert>
     */
    private function cashfreeWatchdogAlerts(): array
    {
        $alerts = [];

        foreach (app(ProductionWatchdogService::class)->collectCriticalAlerts() as $alert) {
            if (! in_array($alert->key, ['cashfree:paid_missing_order', 'cashfree:webhook_failures'], true)) {
                continue;
            }

            $alerts[$alert->key] = $alert;
        }

        return $alerts;
    }

    /**
     * @return list<string>
     */
    private function cashfreeWatchdogAlertKeys(): array
    {
        return array_keys($this->cashfreeWatchdogAlerts());
    }

    private function createCashfreePaidWebhookWithoutDeskOrder(
        string $orderId,
        string $paymentId,
        Carbon $at,
        string $status = CashfreeWebhookLog::STATUS_FAILED,
    ): void {
        $payload = [
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => $at->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => $orderId,
                    'order_amount' => 2,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => $paymentId,
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => 1,
                    'payment_currency' => 'INR',
                    'payment_time' => $at->toIso8601String(),
                    'payment_group' => 'upi',
                ],
                'customer_details' => [
                    'customer_name' => 'Jane Doe',
                    'customer_email' => 'test@gmail.com',
                    'customer_phone' => '9908734801',
                ],
            ],
        ];

        CashfreeWebhookLog::query()->create([
            'cf_payment_id' => $paymentId,
            'request_payload' => $payload,
            'request_headers' => [],
            'raw_body' => json_encode($payload),
            'received_at' => $at,
            'processing_status' => $status,
            'processing_error' => 'P13 watchdog fixture',
            'processed_at' => $at,
        ]);
    }
}
