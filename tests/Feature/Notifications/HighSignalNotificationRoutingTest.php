<?php

namespace Tests\Feature\Notifications;

use App\Enums\AssignmentOrigin;
use App\Enums\BonvoiceCallAlertType;
use App\Enums\IncidentSource;
use App\Enums\RefundStatus;
use App\Enums\TeamAvailabilityStatus;
use App\Models\BonvoiceCallAlert;
use App\Models\BonvoiceCallEvent;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\LateLoginGateNotification;
use App\Notifications\OperationalAcplNotification;
use App\Notifications\OperationalLowStockNotification;
use App\Notifications\OperationalShiprocketExceptionNotification;
use App\Notifications\RefundRequestSubmittedNotification;
use App\Notifications\ServiceCaseAssignedNotification;
use App\Notifications\ServiceCaseReassignedNotification;
use App\Services\AutomationIdentityService;
use App\Services\Bonvoice\BonvoiceLiveCallAssistService;
use App\Services\IncidentReferenceService;
use App\Services\Notifications\NotificationRecipientResolver;
use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Operations\LateLoginGateService;
use App\Services\Operations\PresenceEngineService;
use App\Services\RefundNotificationService;
use App\Services\ServiceCaseAssignmentService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HighSignalNotificationRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        config([
            'cashfree.system_user_email' => 'superadmin@radium.local',
            'automation.display_name' => 'Ira',
            'service_case_assignment.automation_grace_period_enabled' => false,
            'desk_notification_routing.refund_manual_review_emails' => ['shipra@radiumbox.com'],
            'desk_notification_routing.late_login_blocked_emails' => ['shipra@radiumbox.com'],
            'desk_notification_routing.low_stock_emails' => [
                'dileep@radiumbox.com',
                'avinash@radiumbox.com',
                'ravi@radiumbox.com',
            ],
            'desk_notification_routing.shiprocket_rto_emails' => [
                'avinash@radiumbox.com',
                'dileep@radiumbox.com',
                'sumit@radiumbox.com',
            ],
            'desk_notification_routing.shiprocket_exception_emails' => [
                'avinash@radiumbox.com',
                'dileep@radiumbox.com',
                'sumit@radiumbox.com',
            ],
            'desk_notification_routing.operational_alerts.low_stock' => 'desk_notification_routing.low_stock_emails',
            'desk_notification_routing.operational_alerts.shiprocket_exception' => 'desk_notification_routing.shiprocket_exception_emails',
            'desk_notification_routing.ivr_persistent_bell_enabled' => false,
            'desk_notification_routing.acpl_sync_failed.failure_threshold' => 3,
            'desk_notification_routing.acpl_sync_failed.window_minutes' => 15,
            'desk_notification_routing.acpl_sync_failed.cooldown_minutes' => 60,
            'operational_role_alerts.low_stock_branch_codes' => ['DELHI-RETAIL'],
        ]);
    }

    public function test_self_reassignment_sends_no_assignment_notification(): void
    {
        Notification::fake();

        $vanshika = User::factory()->create([
            'name' => 'Vanshika',
            'first_name' => 'Vanshika',
            'email' => 'vanshika@radiumbox.com',
        ]);
        $vanshika->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $incident = $this->createOpenIncident();
        $incident->update([
            'assigned_to_user_id' => $vanshika->id,
            'assignment_origin' => AssignmentOrigin::Manual,
        ]);

        app(ServiceCaseAssignmentService::class)->reassign($incident->fresh(), $vanshika, $vanshika);

        Notification::assertNotSentTo($vanshika, ServiceCaseReassignedNotification::class);
        Notification::assertNotSentTo($vanshika, ServiceCaseAssignedNotification::class);
    }

    public function test_incoming_call_side_path_skips_persistent_bell_when_disabled(): void
    {
        Notification::fake();
        config([
            'operator_alerts.enabled' => false,
            'desk_notification_routing.ivr_persistent_bell_enabled' => false,
        ]);

        $agent = User::factory()->create(['is_active' => true, 'email' => 'agent@radiumbox.com']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $event = BonvoiceCallEvent::query()->create([
            'call_id' => 'p19-call-'.Str::uuid(),
            'event_id' => 'evt-'.Str::uuid(),
            'account_id' => 'acct',
            'direction' => 'inbound',
            'status' => 'Ringing',
            'leg' => 'A',
            'customer_phone' => '9876543210',
            'payload' => [],
        ]);

        $alert = BonvoiceCallAlert::query()->create([
            'bonvoice_call_event_id' => $event->id,
            'call_id' => $event->call_id,
            'user_id' => $agent->id,
            'alert_type' => BonvoiceCallAlertType::UnknownCaller,
            'customer_phone' => '9876543210',
            'notified_at' => now(),
        ]);

        $service = app(BonvoiceLiveCallAssistService::class);
        $method = new \ReflectionMethod($service, 'sendNotificationSafely');
        $method->setAccessible(true);
        $method->invoke($service, $agent, $alert);

        Notification::assertNothingSent();
    }

    public function test_refund_submission_notifies_shipra_only(): void
    {
        Notification::fake();

        $shipra = User::factory()->create(['email' => 'shipra@radiumbox.com', 'is_active' => true]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $shipra->givePermissionTo('refunds.review');

        $ravi = User::factory()->create(['email' => 'ravi@radiumbox.com', 'is_active' => true]);
        $ravi->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        $ravi->givePermissionTo('refunds.review');

        $requester = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => 'RD-REF-P19-'.uniqid(),
            'serial_number' => 'SN-REF-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $requester->id,
        ]);
        $refund = RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'RF-P19-'.uniqid(),
            'requested_by' => $requester->id,
            'amount' => '100.00',
            'reason' => 'Test',
            'status' => RefundStatus::Pending,
        ]);

        app(RefundNotificationService::class)->notifyApproversOfSubmission($refund);

        Notification::assertSentToTimes($shipra, RefundRequestSubmittedNotification::class, 1);
        Notification::assertNotSentTo($ravi, RefundRequestSubmittedNotification::class);
    }

    public function test_late_login_blocked_notifies_shipra_only(): void
    {
        Notification::fake();

        $shipra = User::factory()->create(['email' => 'shipra@radiumbox.com', 'is_active' => true]);
        $ravi = User::factory()->create(['email' => 'ravi@radiumbox.com', 'is_active' => true]);
        $ravi->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        config(['desk_notification_routing.late_login_blocked_emails' => ['shipra@radiumbox.com']]);

        $gate = app(LateLoginGateService::class);
        $reflection = new \ReflectionClass($gate);
        $method = $reflection->getMethod('notifyRecipients');
        $method->setAccessible(true);
        $method->invoke(
            $gate,
            app(NotificationRecipientResolver::class)->lateLoginBlockedRecipients(),
            'Late login blocked',
            'Blocked message',
            route('dashboard'),
            'Telegram body',
        );

        Notification::assertSentToTimes($shipra, LateLoginGateNotification::class, 1);
        Notification::assertNotSentTo($ravi, LateLoginGateNotification::class);
    }

    public function test_acpl_sync_failed_requires_three_failures_before_alert(): void
    {
        Cache::flush();

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $hooks = app(OperationalAlertHooks::class);

        $hooks->acplApiFailure('lookup', 'failure 1');
        $hooks->acplApiFailure('lookup', 'failure 2');
        $this->assertSame(0, $admin->notifications()->where('type', OperationalAcplNotification::class)->count());

        $hooks->acplApiFailure('lookup', 'failure 3');
        $this->assertSame(1, $admin->notifications()->where('type', OperationalAcplNotification::class)->count());

        $hooks->acplApiFailure('lookup', 'failure 4');
        $this->assertSame(1, $admin->notifications()->where('type', OperationalAcplNotification::class)->count());
    }

    public function test_low_stock_notifies_configured_operators_only(): void
    {
        Cache::flush();

        $dileep = User::factory()->create(['email' => 'dileep@radiumbox.com', 'is_active' => true]);
        $avinash = User::factory()->create(['email' => 'avinash@radiumbox.com', 'is_active' => true]);
        $ravi = User::factory()->create(['email' => 'ravi@radiumbox.com', 'is_active' => true]);
        $agent = User::factory()->create(['email' => 'agent@radiumbox.com', 'is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $product = InventoryProduct::query()->create([
            'sku' => 'P19-SKU-'.uniqid(),
            'name' => 'Serialized',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_active' => true,
            'is_serialized' => true,
            'reorder_level' => 10,
        ]);
        $branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);

        app(OperationalAlertHooks::class)->lowStockAfterDeduction($product, $branch, 2);

        $this->assertSame(1, $dileep->notifications()->where('type', OperationalLowStockNotification::class)->count());
        $this->assertSame(1, $avinash->notifications()->where('type', OperationalLowStockNotification::class)->count());
        $this->assertSame(1, $ravi->notifications()->where('type', OperationalLowStockNotification::class)->count());
        $this->assertSame(0, $agent->notifications()->where('type', OperationalLowStockNotification::class)->count());
    }

    public function test_shiprocket_rto_notifies_configured_recipients_not_ravi(): void
    {
        Cache::flush();

        $avinash = User::factory()->create(['email' => 'avinash@radiumbox.com', 'is_active' => true]);
        $dileep = User::factory()->create(['email' => 'dileep@radiumbox.com', 'is_active' => true]);
        $sumit = User::factory()->create(['email' => 'sumit@radiumbox.com', 'is_active' => true]);
        $ravi = User::factory()->create(['email' => 'ravi@radiumbox.com', 'is_active' => true]);
        $ravi->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $shipment = Shipment::query()->create([
            'shipment_no' => 'SH-RTO-'.uniqid(),
            'provider' => 'shiprocket',
            'status' => 'awb_assigned',
            'awb' => 'AWB-RTO-1',
            'idempotency_key' => 'rto:'.uniqid(),
            'correlation_id' => (string) Str::uuid(),
        ]);

        app(OperationalAlertHooks::class)->shiprocketException($shipment, 'rto', 'RTO in transit');

        $this->assertSame(1, $avinash->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(1, $dileep->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(1, $sumit->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $ravi->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
    }

    #[DataProvider('shiprocketExceptionStatesExcludingRtoProvider')]
    public function test_shiprocket_exception_states_notify_dispatch_team_not_ravi_or_shipra(
        string $state,
        string $detail,
    ): void {
        Cache::flush();

        $avinash = User::factory()->create(['email' => 'avinash@radiumbox.com', 'is_active' => true]);
        $dileep = User::factory()->create(['email' => 'dileep@radiumbox.com', 'is_active' => true]);
        $sumit = User::factory()->create(['email' => 'sumit@radiumbox.com', 'is_active' => true]);
        $ravi = User::factory()->create(['email' => 'ravi@radiumbox.com', 'is_active' => true]);
        $ravi->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        $shipra = User::factory()->create(['email' => 'shipra@radiumbox.com', 'is_active' => true]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        $shipra->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $shipment = Shipment::query()->create([
            'shipment_no' => 'SH-EX-'.uniqid(),
            'provider' => 'shiprocket',
            'status' => 'awb_assigned',
            'awb' => 'AWB-EX-'.uniqid(),
            'idempotency_key' => 'ex:'.$state.':'.uniqid(),
            'correlation_id' => (string) Str::uuid(),
        ]);

        app(OperationalAlertHooks::class)->shiprocketException($shipment, $state, $detail);

        $this->assertSame(1, $avinash->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(1, $dileep->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(1, $sumit->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $ravi->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $shipra->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function shiprocketExceptionStatesExcludingRtoProvider(): array
    {
        return [
            'ndr' => ['ndr', 'Delivery failed at hub'],
            'awb_failed' => ['awb_failed', 'AWB generation failed'],
            'label_failed' => ['label_failed', 'Label print failed'],
            'pickup_failed' => ['pickup_failed', 'Courier pickup failed'],
        ];
    }

    public function test_auto_assigned_service_case_still_sends_no_assignment_notification(): void
    {
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        User::factory()->create([
            'name' => 'Ravi Kumar',
            'first_name' => 'Ravi',
            'email' => 'superadmin@radium.local',
            'is_active' => true,
        ]);

        $systemUser = app(AutomationIdentityService::class)->systemUser();
        $agent = $this->createAvailableAgent('auto-routing@test.com', 'Agent');
        $incident = $this->createOpenIncident();

        app(ServiceCaseAssignmentService::class)->assignOnCreate($incident, $systemUser);

        Notification::assertNotSentTo($agent, ServiceCaseAssignedNotification::class);

        Carbon::setTestNow();
    }

    private function createAvailableAgent(string $email, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
            'availability_updated_at' => now(),
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        app(PresenceEngineService::class)->startSession($user);

        return $user->fresh();
    }

    private function createOpenIncident(): Incident
    {
        $actor = User::factory()->create();

        $order = Order::query()->create([
            'order_id' => 'RD-P19-'.uniqid(),
            'serial_number' => 'SN-P19-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'P19 routing',
            'description' => 'P19 routing.',
            'status' => 'open',
            'created_by' => $actor->id,
        ]);
    }
}
