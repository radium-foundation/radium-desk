<?php

namespace Tests\Feature\Console;

use App\Enums\OutboxEventStatus;
use App\Models\AuditLog;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Services\IncomingEmail\IncomingEmailOutboxWriter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PruneOperationalLogsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'Asia/Kolkata'));
        config(['log_pruning.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dry_run_reports_counts_and_deletes_nothing(): void
    {
        $this->seedRetentionFixtures();

        $this->artisan('desk:prune-operational-logs', ['--dry-run' => true])
            ->expectsOutputToContain('interakt_webhook_logs: candidates=1 deleted=0')
            ->expectsOutputToContain('outbox_events: candidates=1 deleted=0')
            ->assertSuccessful();

        $this->assertSame(2, (int) DB::table('interakt_webhook_logs')->count());
        $this->assertSame(6, OutboxEvent::query()->count());
    }

    public function test_pruning_respects_per_table_retention_windows(): void
    {
        $this->seedRetentionFixtures();

        $this->artisan('desk:prune-operational-logs')
            ->assertSuccessful();

        $this->assertSame(1, (int) DB::table('interakt_webhook_logs')->count());
        $this->assertDatabaseMissing('interakt_webhook_logs', ['processing_status' => 'stale']);
        $this->assertDatabaseHas('interakt_webhook_logs', ['processing_status' => 'fresh']);

        $this->assertSame(1, (int) DB::table('cashfree_webhook_logs')->count());
        $this->assertSame(1, (int) DB::table('bonvoice_webhook_logs')->count());
        $this->assertSame(1, (int) DB::table('notifications')->count());
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_outbox_pruning_preserves_non_completed_rows_even_when_old(): void
    {
        $this->seedRetentionFixtures();

        $this->artisan('desk:prune-operational-logs', ['--table' => 'outbox_events'])
            ->assertSuccessful();

        $this->assertSame(0, OutboxEvent::query()->where('idempotency_key', 'ops.prune.outbox.old-completed')->count());
        $this->assertSame(1, OutboxEvent::query()->where('idempotency_key', 'ops.prune.outbox.old-pending')->count());
        $this->assertSame(1, OutboxEvent::query()->where('idempotency_key', 'ops.prune.outbox.old-processing')->count());
        $this->assertSame(1, OutboxEvent::query()->where('idempotency_key', 'ops.prune.outbox.old-failed')->count());
        $this->assertSame(1, OutboxEvent::query()->where('idempotency_key', 'ops.prune.outbox.recent-completed')->count());
        $this->assertSame(1, OutboxEvent::query()->where('idempotency_key', 'ops.prune.outbox.completed-null-processed')->count());
    }

    public function test_chunk_and_max_chunks_cap_deletes_for_uuid_notifications(): void
    {
        $user = User::factory()->create();
        $now = now();

        foreach (range(1, 250) as $index) {
            DB::table('notifications')->insert([
                'id' => (string) str()->uuid(),
                'type' => 'App\\Notifications\\TestNotification',
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => '{}',
                'created_at' => $now->copy()->subDays(90),
                'updated_at' => $now->copy()->subDays(90),
            ]);
        }

        DB::table('notifications')->insert([
            'id' => (string) str()->uuid(),
            'type' => 'App\\Notifications\\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => '{}',
            'created_at' => $now->copy()->subDays(5),
            'updated_at' => $now->copy()->subDays(5),
        ]);

        $this->artisan('desk:prune-operational-logs', [
            '--table' => 'notifications',
            '--chunk' => 100,
            '--max-chunks' => 2,
            '--sleep-ms' => 0,
        ])->assertSuccessful();

        $remaining = (int) DB::table('notifications')->count();
        $this->assertSame(51, $remaining);
    }

    public function test_scheduler_registers_command_at_midnight_ist(): void
    {
        Artisan::call('list');
        $events = collect(app(Schedule::class)->events());
        $event = $events->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'desk:prune-operational-logs'),
        );

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('0 0 * * *', $event->getExpression());
        $this->assertSame('Asia/Kolkata', $event->timezone);
        $this->assertTrue($event->runInBackground);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, (int) $event->expiresAt);

        Carbon::setTestNow(Carbon::parse('2026-12-12 00:00:00', 'Asia/Kolkata'));
        $this->assertTrue($event->isDue(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-12 00:01:00', 'Asia/Kolkata'));
        $this->assertFalse($event->isDue(app()));
    }

    public function test_invalid_table_option_fails(): void
    {
        $this->artisan('desk:prune-operational-logs', ['--table' => 'users'])
            ->assertFailed();
    }

    private function seedRetentionFixtures(): void
    {
        $user = User::factory()->create();
        $now = now();

        DB::table('interakt_webhook_logs')->insert([
            [
                'payload' => json_encode(['k' => 'stale'], JSON_THROW_ON_ERROR),
                'raw_body' => '{}',
                'request_headers' => json_encode([], JSON_THROW_ON_ERROR),
                'processing_status' => 'stale',
                'received_at' => $now->copy()->subDays(40),
                'created_at' => $now->copy()->subDays(40),
                'updated_at' => $now->copy()->subDays(40),
            ],
            [
                'payload' => json_encode(['k' => 'fresh'], JSON_THROW_ON_ERROR),
                'raw_body' => '{}',
                'request_headers' => json_encode([], JSON_THROW_ON_ERROR),
                'processing_status' => 'fresh',
                'received_at' => $now->copy()->subDays(5),
                'created_at' => $now->copy()->subDays(5),
                'updated_at' => $now->copy()->subDays(5),
            ],
        ]);

        DB::table('cashfree_webhook_logs')->insert([
            [
                'request_headers' => json_encode([], JSON_THROW_ON_ERROR),
                'request_payload' => json_encode(['t' => 'stale'], JSON_THROW_ON_ERROR),
                'raw_body' => '{}',
                'received_at' => $now->copy()->subDays(90),
                'created_at' => $now->copy()->subDays(90),
                'updated_at' => $now->copy()->subDays(90),
            ],
            [
                'request_headers' => json_encode([], JSON_THROW_ON_ERROR),
                'request_payload' => json_encode(['t' => 'fresh'], JSON_THROW_ON_ERROR),
                'raw_body' => '{}',
                'received_at' => $now->copy()->subDays(10),
                'created_at' => $now->copy()->subDays(10),
                'updated_at' => $now->copy()->subDays(10),
            ],
        ]);

        DB::table('bonvoice_webhook_logs')->insert([
            [
                'payload' => json_encode(['k' => 'stale'], JSON_THROW_ON_ERROR),
                'raw_body' => '{}',
                'request_headers' => json_encode([], JSON_THROW_ON_ERROR),
                'processing_status' => 'received',
                'received_at' => $now->copy()->subDays(90),
                'created_at' => $now->copy()->subDays(90),
                'updated_at' => $now->copy()->subDays(90),
            ],
            [
                'payload' => json_encode(['k' => 'fresh'], JSON_THROW_ON_ERROR),
                'raw_body' => '{}',
                'request_headers' => json_encode([], JSON_THROW_ON_ERROR),
                'processing_status' => 'received',
                'received_at' => $now->copy()->subDays(10),
                'created_at' => $now->copy()->subDays(10),
                'updated_at' => $now->copy()->subDays(10),
            ],
        ]);

        DB::table('notifications')->insert([
            [
                'id' => (string) str()->uuid(),
                'type' => 'App\\Notifications\\TestNotification',
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => '{}',
                'created_at' => $now->copy()->subDays(90),
                'updated_at' => $now->copy()->subDays(90),
            ],
            [
                'id' => (string) str()->uuid(),
                'type' => 'App\\Notifications\\TestNotification',
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => '{}',
                'created_at' => $now->copy()->subDays(10),
                'updated_at' => $now->copy()->subDays(10),
            ],
        ]);

        AuditLog::query()->create([
            'user_id' => $user->id,
            'event' => 'ops.prune.stale',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'old_values' => [],
            'new_values' => [],
        ])->forceFill(['created_at' => $now->copy()->subDays(200)])->save();

        AuditLog::query()->create([
            'user_id' => $user->id,
            'event' => 'ops.prune.fresh',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'old_values' => [],
            'new_values' => [],
        ])->forceFill(['created_at' => $now->copy()->subDays(30)])->save();

        $outbox = [
            'event_type' => IncomingEmailOutboxWriter::EVENT_TYPE,
            'aggregate_type' => IncomingEmailOutboxWriter::AGGREGATE_TYPE,
            'aggregate_id' => 1,
            'payload' => ['incoming_email_message_id' => 1],
            'attempts' => 1,
            'available_at' => $now->copy()->subDays(40),
        ];

        OutboxEvent::query()->create(array_merge($outbox, [
            'idempotency_key' => 'ops.prune.outbox.old-completed',
            'status' => OutboxEventStatus::Completed,
            'processed_at' => $now->copy()->subDays(40),
        ]));

        OutboxEvent::query()->create(array_merge($outbox, [
            'idempotency_key' => 'ops.prune.outbox.recent-completed',
            'status' => OutboxEventStatus::Completed,
            'processed_at' => $now->copy()->subDays(5),
            'aggregate_id' => 2,
        ]));

        OutboxEvent::query()->create(array_merge($outbox, [
            'idempotency_key' => 'ops.prune.outbox.old-pending',
            'status' => OutboxEventStatus::Pending,
            'attempts' => 0,
            'available_at' => $now->copy()->subDays(40),
            'aggregate_id' => 3,
        ]));

        OutboxEvent::query()->create(array_merge($outbox, [
            'idempotency_key' => 'ops.prune.outbox.old-processing',
            'status' => OutboxEventStatus::Processing,
            'aggregate_id' => 4,
        ]));

        OutboxEvent::query()->create(array_merge($outbox, [
            'idempotency_key' => 'ops.prune.outbox.old-failed',
            'status' => OutboxEventStatus::Failed,
            'available_at' => $now->copy()->subDays(40),
            'aggregate_id' => 5,
        ]));

        OutboxEvent::query()->create(array_merge($outbox, [
            'idempotency_key' => 'ops.prune.outbox.completed-null-processed',
            'status' => OutboxEventStatus::Completed,
            'processed_at' => null,
            'available_at' => $now->copy()->subDays(40),
            'aggregate_id' => 6,
        ]));
    }
}