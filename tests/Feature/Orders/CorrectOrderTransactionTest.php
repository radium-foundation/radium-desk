<?php

namespace Tests\Feature\Orders;

use App\Data\Operations\IraMorningBriefing;
use App\Data\Operations\IraOperationalSnapshotData;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Jobs\SendServiceReferenceDriverGuideJob;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Notifications\TransactionCompletedNotification;
use App\Services\Customer360Service;
use App\Services\IncidentReferenceService;
use App\Services\Operations\AwOrderDailyCountService;
use App\Services\Operations\IraBriefingFormatter;
use App\Services\OrderActivityTimelineService;
use App\Services\OrderTransactionService;
use App\Services\ServiceCaseActivityTimelineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CorrectOrderTransactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * @return array{0: User, 1: Order, 2: Incident}
     */
    private function lockedOrderCase(string $role = RolePermissionSeeder::ROLE_ADMIN): array
    {
        $actor = User::factory()->create(['name' => 'Correction Actor']);
        $actor->assignRole($role);

        $completedAt = Carbon::parse('2026-12-01 14:30:00');

        $order = Order::query()->create([
            'order_id' => 'RD-CORRECT-'.$role,
            'serial_number' => 'SN-CORRECT-'.$role,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-OLD-001',
            'completed_at' => $completedAt,
            'status' => 'active',
            'transaction_assigned_by' => $actor->id,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Correct ref case',
            'description' => 'Locked order.',
            'status' => IncidentStatus::Closed->value,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return [$actor, $order, $incident];
    }

    public function test_privileged_roles_can_correct_locked_reference_without_note(): void
    {
        Queue::fake();
        Notification::fake();

        foreach ([
            RolePermissionSeeder::ROLE_SUPERADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ] as $role) {
            [$actor, $order, $incident] = $this->lockedOrderCase($role);
            $completedAt = $order->completed_at;

            $response = $this->actingAs($actor)->patchJson(route('orders.transaction.correct', $order), [
                'transaction_id' => 'TXN-NEW-'.$role,
            ]);

            $response->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('transaction_id', 'TXN-NEW-'.$role)
                ->assertJsonPath('message', 'Reference number updated.');

            $order->refresh();
            $this->assertSame('TXN-NEW-'.$role, $order->transaction_id);
            $this->assertTrue($completedAt->eq($order->completed_at));
            $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);

            $this->assertDatabaseHas('audit_logs', [
                'event' => 'service_reference.corrected',
                'user_id' => $actor->id,
                'auditable_type' => $order->getMorphClass(),
                'auditable_id' => $order->id,
            ]);

            $audit = AuditLog::query()
                ->where('event', 'service_reference.corrected')
                ->where('auditable_id', $order->id)
                ->latest('id')
                ->first();

            $this->assertSame('TXN-OLD-001', $audit?->old_values['transaction_id'] ?? null);
            $this->assertSame('TXN-NEW-'.$role, $audit?->new_values['transaction_id'] ?? null);
            $this->assertArrayNotHasKey('note', $audit?->new_values ?? []);

            Queue::assertNothingPushed();
            Notification::assertNothingSent();
        }
    }

    public function test_admin_can_correct_with_optional_note(): void
    {
        [$admin, $order] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)->patchJson(route('orders.transaction.correct', $order), [
            'transaction_id' => 'TXN-WHITELIST',
            'note' => 'Already whitelisted',
        ])->assertOk();

        $audit = AuditLog::query()
            ->where('event', 'service_reference.corrected')
            ->where('auditable_id', $order->id)
            ->first();

        $this->assertSame('Already whitelisted', $audit?->new_values['note'] ?? null);
    }

    public function test_support_roles_receive_403_and_do_not_see_pencil_in_customer_360(): void
    {
        [$admin, $order, $incident] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        foreach ([
            RolePermissionSeeder::ROLE_AGENT,
            RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST,
            RolePermissionSeeder::ROLE_CUSTOMER_COORDINATOR,
        ] as $role) {
            $viewer = User::factory()->create();
            $viewer->assignRole($role);

            $this->actingAs($viewer)
                ->patchJson(route('orders.transaction.correct', $order), [
                    'transaction_id' => 'TXN-DENIED',
                ])
                ->assertForbidden();

            $html = $this->actingAs($viewer)
                ->get(route('dashboard.service-cases.customer-360', $incident))
                ->assertOk()
                ->getContent();

            $this->assertStringNotContainsString('data-c360-ref-no-edit', $html);
            $this->assertStringNotContainsString('title="Correct Ref. No."', $html);
        }

        $employee = User::factory()->create();
        $employee->assignRole(RolePermissionSeeder::ROLE_EMPLOYEE);
        $this->actingAs($employee)
            ->patchJson(route('orders.transaction.correct', $order), [
                'transaction_id' => 'TXN-EMP-DENIED',
            ])
            ->assertForbidden();
    }

    public function test_unchanged_reference_returns_422_from_service(): void
    {
        [$admin, $order] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        $this->expectException(ValidationException::class);

        app(OrderTransactionService::class)->correctTransactionId(
            order: $order,
            newTransactionId: 'TXN-OLD-001',
            note: null,
            actor: $admin,
        );
    }

    public function test_empty_reference_returns_422_from_service(): void
    {
        [$admin, $order] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        $this->expectException(ValidationException::class);

        app(OrderTransactionService::class)->correctTransactionId(
            order: $order,
            newTransactionId: '',
            note: null,
            actor: $admin,
        );
    }

    public function test_duplicate_reference_returns_422_over_http(): void
    {
        [$admin, $order] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)
            ->patchJson(route('orders.transaction.correct', $order), [
                'transaction_id' => 'TXN-VALIDATION-HTTP',
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->patchJson(route('orders.transaction.correct', $order->fresh()), [
                'transaction_id' => 'TXN-VALIDATION-HTTP',
            ])
            ->assertStatus(422);
    }

    public function test_awoc_counts_and_ira_briefing_line_follows_awo(): void
    {
        Queue::fake();
        Notification::fake();

        config([
            'app.timezone' => 'Asia/Kolkata',
            'operations_aw_orders.daily_telegram.report_timezone' => 'Asia/Kolkata',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00', 'Asia/Kolkata'));

        [$admin, $order] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);
        $order->forceFill(['transaction_id' => 'AW-08-12-26-00'])->save();
        $this->actingAs($admin)->patchJson(route('orders.transaction.correct', $order->fresh()), [
            'transaction_id' => 'AW-08-12-26-01',
        ])->assertOk();

        $countService = app(AwOrderDailyCountService::class);
        $reportDate = Carbon::parse('2026-12-09', 'Asia/Kolkata')->startOfDay();

        $this->assertSame(1, $countService->countAwReferenceChangedForReportDate($reportDate));
        $this->assertSame(0, $countService->countAwReferenceChangedForReportDate($countService->previousReportDate()));
        $this->assertStringContainsString('AWOC: 1 (09 Dec)', $countService->formatSummaryMessage($reportDate, 0));

        $briefing = new IraMorningBriefing(
            greeting: 'Good morning.',
            summary: 'Operations summary.',
            healthStatus: 'healthy',
            highlights: [],
            risks: [],
            recommendations: [],
            snapshot: new IraOperationalSnapshotData(
                date: '2026-12-09',
                operations: [
                    'action_required' => 1,
                    'scheduled_today' => 0,
                    'waiting' => 0,
                    'overdue' => 0,
                    'warning' => 0,
                    'attention' => 0,
                ],
                team: [
                    'available' => 1,
                    'leave' => 0,
                    'total_members' => 1,
                    'average_active_seconds' => 0,
                ],
                performance: ['completed_cases' => 0],
            ),
        );

        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00', 'Asia/Kolkata'));

        $message = app(IraBriefingFormatter::class)->format($briefing, 'Ravi', Carbon::now())->telegramMessage;
        $awoPos = strpos($message, 'AWO:');
        $awocPos = strpos($message, 'AWOC:');

        $this->assertNotFalse($awoPos);
        $this->assertNotFalse($awocPos);
        $this->assertGreaterThan($awoPos, $awocPos);
        $this->assertStringContainsString('AWOC: 1 (09 Dec)', $message);

        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_privileged_user_sees_pencil_on_customer_360_when_locked(): void
    {
        [$admin, $order, $incident] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        $html = $this->actingAs($admin)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-c360-ref-no-edit', $html);
        $this->assertStringContainsString('Correct Ref. No.', $html);
        $this->assertStringContainsString('TXN-OLD-001', $html);
    }

    public function test_correction_does_not_dispatch_driver_guide_or_completion_notification(): void
    {
        Queue::fake();
        Notification::fake();

        [$admin, $order] = $this->lockedOrderCase(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)->patchJson(route('orders.transaction.correct', $order), [
            'transaction_id' => 'TXN-SAFE-1',
        ])->assertOk();

        Queue::assertNotPushed(SendServiceReferenceDriverGuideJob::class);
        Notification::assertNotSentTo($admin, TransactionCompletedNotification::class);
    }

    public function test_correcting_a_completed_reference_updates_actor_tooltip_activity_and_timeline(): void
    {
        Queue::fake();
        Notification::fake();

        $original = User::factory()->create([
            'name' => 'Shipra Singh',
            'first_name' => 'Shipra',
        ]);
        $original->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $editor = User::factory()->create([
            'name' => 'Dileep Kumar',
            'first_name' => 'Dileep',
        ]);
        $editor->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $completedAt = Carbon::parse('2026-12-02 18:42:00', 'Asia/Kolkata');
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:15:00', 'Asia/Kolkata'));

        $order = Order::query()->create([
            'order_id' => 'RDS3659',
            'serial_number' => 'SN-RDS3659',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-ORIGINAL',
            'completed_at' => $completedAt,
            'status' => 'active',
            'transaction_assigned_by' => $original->id,
            'created_by' => $original->id,
            'updated_by' => $original->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Already whitelisted',
            'description' => 'Locked order.',
            'status' => IncidentStatus::Closed->value,
            'created_by' => $original->id,
            'updated_by' => $original->id,
        ]);

        $this->actingAs($editor)->patchJson(route('orders.transaction.correct', $order), [
            'transaction_id' => '3588811',
            'note' => 'Re-processed RD',
        ])->assertOk();

        $order->refresh()->load(['transactionAssigner', 'latestServiceReferenceCorrection.user']);

        $this->assertSame('3588811', $order->transaction_id);
        $this->assertSame($editor->id, $order->transaction_assigned_by);
        $this->assertTrue($completedAt->eq($order->completed_at));
        $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);

        $tooltip = $order->transactionAssignTooltipHtml();
        $this->assertStringContainsString('Assigned by Shipra', $tooltip);
        $this->assertStringContainsString('Updated by Dileep', $tooltip);
        $this->assertStringContainsString('3588811', $tooltip);
        $this->assertStringContainsString('02 Dec 2026, 06:42 PM', $tooltip);
        $this->assertStringContainsString('16 Dec 2026, 12:15 PM', $tooltip);
        $this->assertStringContainsString('Updated by Dileep', $order->transactionAssignAriaLabel());

        $activity = app(OrderActivityTimelineService::class)->forOrder($order);
        $activityEntry = $activity->first(fn ($entry): bool => $entry->title === 'Service Reference updated');
        $this->assertNotNull($activityEntry);
        $this->assertSame('TXN-ORIGINAL → 3588811', $activityEntry->detail);
        $this->assertStringContainsString('Dileep', $activityEntry->actor->displayName);

        $caseActivity = app(ServiceCaseActivityTimelineService::class)->forIncident($incident->fresh());
        $caseEntry = $caseActivity->first(fn ($entry): bool => $entry->title === 'Service Reference updated');
        $this->assertNotNull($caseEntry);
        $this->assertSame('TXN-ORIGINAL → 3588811', $caseEntry->body);

        $timeline = app(Customer360Service::class)->timelineTabPayload($incident->fresh());
        $html = $timeline['html'];
        $this->assertStringContainsString('Service Reference updated', $html);
        $this->assertStringContainsString('TXN-ORIGINAL → 3588811', $html);
        $this->assertStringContainsString('Dileep', $html);
        $this->assertMatchesRegularExpression('/data-timeline-filter="[^"]*system[^"]*"/', $html);

        $matchingRows = $timeline['timeline']->items()
            ->filter(fn ($item): bool => str_contains($item->title, 'Service Reference updated'));
        $this->assertCount(1, $matchingRows);
        $matching = $matchingRows->first();
        $this->assertNotNull($matching);
        $this->assertFalse($matching->isCluster);
        $this->assertSame(1, $matching->rawCount);
        $this->assertStringContainsString('Dileep', $matching->title);
        $this->assertStringContainsString('TXN-ORIGINAL → 3588811', (string) $matching->summary);
        $this->assertStringNotContainsString('system updates', strtolower($matching->title));
        $this->assertTrue($matching->matchesFilter('all'));
        $this->assertTrue($matching->matchesFilter('system'));

        Queue::assertNothingPushed();
        Notification::assertNothingSent();

        Carbon::setTestNow();
    }
}
