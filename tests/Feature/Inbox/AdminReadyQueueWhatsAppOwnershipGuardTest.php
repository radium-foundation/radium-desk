<?php

namespace Tests\Feature\Inbox;

use App\Enums\AssignmentOrigin;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\OperationQueue;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Models\BonvoiceCallEvent;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Services\ServiceCaseAssignmentService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\DeviceModelSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminReadyQueueWhatsAppOwnershipGuardTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    private const CUSTOMER_PHONE = '9876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DeviceModelSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
        ]);
    }

    public function test_whatsapp_reply_keeps_ready_queue_admin_and_still_sends(): void
    {
        $admin = $this->admin('Ready Admin');
        $agent = $this->supportAgent('Replying Agent');
        $incident = $this->readyQueueIncident($admin, assignee: $admin);
        $this->assertInAdminReadyQueue($incident, $admin);
        $this->seedInbound('wamid.RQ-IN', 'Customer message');

        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.RQ-OUT']]], 200),
        ]);

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.reply', self::WA_ID), [
                'body' => 'We are adding the service reference.',
            ])
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wa_id' => self::WA_ID,
            'direction' => 'outbound',
            'body' => 'We are adding the service reference.',
            'sent_by_user_id' => $agent->id,
        ]);

        app(WhatsAppCloudInboxService::class)->assignOnReplyIfUnassigned($agent, self::WA_ID);

        $fresh = $this->freshIncident($incident);
        $this->assertSame($admin->id, (int) $fresh->assigned_to_user_id);
        $this->assertSame(AssignmentOrigin::Auto, $fresh->assignment_origin);
        $this->assertInAdminReadyQueue($fresh, $admin);
    }

    public function test_unassigned_ready_queue_case_is_not_taken_by_reply_inbound_or_call(): void
    {
        $admin = $this->admin('Ready Admin');
        $agent = $this->supportAgent('Kanchan', '9100000099');
        $incident = $this->readyQueueIncident($admin, assignee: null);
        $this->assertInAdminReadyQueue($incident, null);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.RQ-PRIOR-OUT',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => self::CUSTOMER_PHONE,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Earlier reply',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'is_auto_reply' => false,
            'sent_by_user_id' => $agent->id,
            'created_at' => now()->subHour(),
        ]);

        $service = app(WhatsAppCloudInboxService::class);
        $service->assignOnReply($agent, self::WA_ID);
        $this->assertNull($incident->fresh()->assigned_to_user_id);

        $inbound = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.RQ-IN-UNASSIGNED',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => self::CUSTOMER_PHONE,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Following up',
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);
        $service->assignOnInboundIfUnassigned($inbound);
        $this->assertNull($incident->fresh()->assigned_to_user_id);

        $call = BonvoiceCallEvent::query()->create([
            'call_id' => 'call-ready-queue-guard',
            'leg' => 'call',
            'customer_phone' => self::CUSTOMER_PHONE,
            'source_number' => self::CUSTOMER_PHONE,
            'destination_number' => '9100000099',
            'direction' => 'inbound',
            'status' => 'ANSWERED',
            'call_type' => '1',
            'started_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);
        $service->assignOnAnsweredBonvoiceCallIfUnassigned($call);

        $fresh = $this->freshIncident($incident);
        $this->assertNull($fresh->assigned_to_user_id);
        $this->assertInAdminReadyQueue($fresh, null);
    }

    public function test_support_owned_case_still_assigns_to_the_replying_agent(): void
    {
        $admin = $this->admin('Ready Admin');
        $agentA = $this->supportAgent('Agent A');
        $agentB = $this->supportAgent('Agent B');
        $incident = $this->readyQueueIncident($admin, assignee: $agentA, origin: AssignmentOrigin::Support);

        $this->assertFalse(app(WhatsAppCloudInboxService::class)->isProtectedAdminReadyQueueIncident($incident->fresh(['order', 'assignee.roles'])));

        app(WhatsAppCloudInboxService::class)->assignOnReply($agentB, self::WA_ID);

        $fresh = $this->freshIncident($incident);
        $this->assertSame($agentB->id, (int) $fresh->assigned_to_user_id);
        $this->assertSame(AssignmentOrigin::Manual, $fresh->assignment_origin);
    }

    public function test_case_with_service_reference_still_assigns_on_reply(): void
    {
        $admin = $this->admin('Ready Admin');
        $agent = $this->supportAgent('Support Agent');
        $incident = $this->readyQueueIncident($admin, assignee: null, transactionId: 'TXN-ALREADY-SET');

        $this->assertFalse(
            app(OperationsQueueClassifier::class)->isReadyForReferenceEntry($incident->fresh(['order'])),
        );

        app(WhatsAppCloudInboxService::class)->assignOnReply($agent, self::WA_ID);

        $this->assertSame($agent->id, (int) $incident->fresh()->assigned_to_user_id);
    }

    public function test_inbox_owner_dropdown_rejects_ready_queue_case_with_workspace_guidance(): void
    {
        $admin = $this->admin('Ready Admin');
        $agent = $this->supportAgent('Inbox Agent');
        $other = $this->supportAgent('Other Agent');
        $incident = $this->readyQueueIncident($admin, assignee: $admin);
        $this->seedInbound('wamid.RQ-DROPDOWN', 'Assign?');

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.owner', self::WA_ID), [
                'assigned_to_user_id' => $other->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.assigned_to_user_id.0',
                WhatsAppCloudInboxService::ADMIN_READY_QUEUE_OWNERSHIP_MESSAGE,
            );

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.owner', self::WA_ID), [
                'assigned_to_user_id' => null,
            ])
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.assigned_to_user_id.0',
                WhatsAppCloudInboxService::ADMIN_READY_QUEUE_OWNERSHIP_MESSAGE,
            );

        $fresh = $this->freshIncident($incident);
        $this->assertSame($admin->id, (int) $fresh->assigned_to_user_id);
        $this->assertInAdminReadyQueue($fresh, $admin);
    }

    public function test_case_workspace_reassign_still_moves_a_ready_queue_case(): void
    {
        $admin = $this->admin('Ready Admin');
        $agent = $this->supportAgent('Workspace Agent');
        $incident = $this->readyQueueIncident($admin, assignee: $admin);

        app(ServiceCaseAssignmentService::class)->reassign($incident->fresh(), $agent, $admin);

        $fresh = $this->freshIncident($incident);
        $this->assertSame($agent->id, (int) $fresh->assigned_to_user_id);
        $this->assertSame(AssignmentOrigin::Manual, $fresh->assignment_origin);
        $this->assertFalse(app(ServiceCaseAssignmentService::class)->isVisibleInAdminReadyQueue($fresh));
    }

    public function test_refund_request_still_removes_ready_queue_case(): void
    {
        $admin = $this->admin('Ready Admin');
        $agent = $this->supportAgent('Refund Agent');
        $incident = $this->readyQueueIncident($admin, assignee: $admin);
        $order = $incident->order;
        $this->assertInAdminReadyQueue($incident, $admin);

        $this->actingAs($agent)->post(route('refunds.store'), [
            'order_id' => $order->id,
            'incident_id' => $incident->id,
            'amount' => 1000,
            'reason' => 'Customer requested cancellation and full refund.',
            'remarks' => 'Customer confirmed refund request through support channel.',
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
        ])->assertRedirect();

        $this->assertNotNull(
            RefundRequest::query()->where('incident_id', $incident->id)->first(),
        );

        $fresh = $this->freshIncident($incident);
        $this->assertSame($admin->id, (int) $fresh->assigned_to_user_id);
        $this->assertFalse(
            app(OperationsQueueClassifier::class)->isReadyForReferenceEntry($fresh),
        );
        $this->assertSame(OperationQueue::BusinessHold, app(OperationsQueueClassifier::class)->classify($fresh));
    }

    private function assertInAdminReadyQueue(Incident $incident, ?User $expectedOwner): void
    {
        $fresh = $this->freshIncident($incident);

        if ($expectedOwner === null) {
            $this->assertNull($fresh->assigned_to_user_id);
        } else {
            $this->assertSame($expectedOwner->id, (int) $fresh->assigned_to_user_id);
        }

        $this->assertTrue(app(OperationsQueueClassifier::class)->isReadyForReferenceEntry($fresh));
        $this->assertTrue(app(ServiceCaseAssignmentService::class)->isVisibleInAdminReadyQueue($fresh));
        $this->assertSame(OperationQueue::ActionRequired, app(OperationsQueueClassifier::class)->classify($fresh));
    }

    private function readyQueueIncident(
        User $creator,
        ?User $assignee,
        AssignmentOrigin $origin = AssignmentOrigin::Auto,
        ?string $transactionId = null,
    ): Incident {
        $deviceModel = DeviceModel::query()->where('name', 'MFS110')->firstOrFail();

        $order = Order::query()->create([
            'order_id' => 'RD-RQ-'.uniqid(),
            'serial_number' => '7881953',
            'device_model' => $deviceModel->name,
            'product_name' => $deviceModel->name,
            'device_model_id' => $deviceModel->id,
            'transaction_id' => $transactionId,
            'customer_name' => 'Ready Queue Customer',
            'customer_email' => 'ready-queue@example.com',
            'customer_phone' => self::CUSTOMER_PHONE,
            'status' => 'active',
            'payment_amount' => 1000,
            'cashfree_payment_id' => 'cf_ready_queue_'.uniqid(),
            'created_by' => $creator->id,
            'radiumbox_sync_status' => RadiumBoxEnrichmentSyncStatus::Synced,
        ]);
        app(RadiumBoxOrderEnrichmentSyncStore::class)->markSynced($order->id);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Cashfree,
            'title' => 'Ready queue WhatsApp guard',
            'description' => 'Ready queue WhatsApp guard.',
            'status' => IncidentStatus::Open,
            'assigned_to_user_id' => $assignee?->id,
            'assignment_origin' => $origin,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);
    }

    private function seedInbound(string $wamid, string $body): void
    {
        WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => self::CUSTOMER_PHONE,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => now()->subMinutes(5),
        ]);
    }

    private function admin(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user;
    }

    private function supportAgent(string $name, ?string $extension = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'bonvoice_extension' => $extension,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function freshIncident(Incident $incident): Incident
    {
        return $incident->fresh([
            'order',
            'assignee.roles',
            'activeWaitingState',
            'activeBusinessHold',
            'supportAppointments',
        ]);
    }
}
