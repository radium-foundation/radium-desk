<?php

namespace Tests\Feature\Cases;

use App\Enums\BusinessHoldType;
use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentStatus;
use App\Enums\OutboxEventStatus;
use App\Enums\RefundStatus;
use App\Enums\RemarkOrigin;
use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\ServiceCaseClosureSource;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\SupportAppointmentStatus;
use App\Enums\WaitingReason;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\BusinessHold;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\RefundRequest;
use App\Models\Remark;
use App\Models\ServiceCaseClosureAttribution;
use App\Models\SupportAppointment;
use App\Models\User;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\Cases\ServiceCaseAutoCloseEngine;
use App\Services\Cases\ServiceCaseAutoCloseProtectionService;
use App\Services\StatutoryInvoice\ServiceStatutoryInvoiceMintOutboxWriter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServiceCaseAutoCloseEngineTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'));
        config([
            'cashfree.system_user_email' => 'superadmin@radium.local',
            'case_auto_close.engine_enabled' => true,
            'case_auto_close.batch_limit' => 50,
            'case_auto_close.examine_limit' => 200,
        ]);
        $this->seedDeskRoles();
        $this->systemUser();
        $this->agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Assigned Agent');
    }

    public function test_disabled_engine_does_not_examine_or_close(): void
    {
        config(['case_auto_close.engine_enabled' => false]);
        [, $incident] = $this->agedCase('RD-OFF');

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'from "incidents"')
                || str_contains(strtolower($query->sql), 'from `incidents`')
                || str_contains(strtolower($query->sql), 'from incidents')) {
                $queries[] = $query->sql;
            }
        });

        $this->artisan('cases:auto-close-agent-miss')
            ->expectsOutputToContain('Agent-miss auto-close is disabled')
            ->assertSuccessful();

        $this->assertSame([], $queries);
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
        $this->assertSame(0, ServiceCaseClosureAttribution::query()->count());
    }

    public function test_overdue_appointment_takes_precedence_over_idle(): void
    {
        [, $incident] = $this->agedCase('RD-BOTH', $this->agent->id);
        $this->schedule($incident, '2026-11-30', 'morning');

        $report = app(ServiceCaseAutoCloseEngine::class)->run();

        $this->assertSame(1, $report->closedOverdue);
        $this->assertSame(0, $report->closedIdle);
        $attribution = ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->sole();
        $this->assertSame(ServiceCaseClosureSource::AutoClosedAgentMiss, $attribution->source);
        $this->assertSame(ServiceCaseAutoCloseRule::OverdueAppointment3d, $attribution->rule_code);
        $this->assertSame($this->agent->id, $attribution->missed_by_user_id);
        $this->assertNull($attribution->close_outcome_id);
        $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);
    }

    public function test_idle_rule_ignores_bulk_updates_and_automated_activity(): void
    {
        [, $untouched] = $this->agedCase('RD-IDLE', $this->agent->id);
        [, $touched] = $this->agedCase('RD-TOUCH', $this->agent->id);
        [, $systemRemark] = $this->agedCase('RD-SYS', $this->agent->id);
        [, $automatedWhatsApp] = $this->agedCase('RD-WA-AUTO', $this->agent->id);

        DB::table('incidents')->where('id', $touched->id)->update(['updated_at' => now()]);
        $this->remark($systemRemark, RemarkOrigin::System, 'customer_waiting_auto_close', now());
        $this->whatsApp($automatedWhatsApp, WhatsAppTemplateTriggerSource::Automation, now());

        $report = app(ServiceCaseAutoCloseEngine::class)->run();

        $this->assertSame(4, $report->closedIdle);
        foreach ([$untouched, $touched, $systemRemark, $automatedWhatsApp] as $incident) {
            $attribution = ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->sole();
            $this->assertSame(ServiceCaseAutoCloseRule::Idle7d, $attribution->rule_code);
            $this->assertSame(ServiceCaseClosureSource::AutoClosedAgentMiss, $attribution->source);
        }
    }

    public function test_meaningful_manual_activity_resets_the_idle_clock(): void
    {
        [, $remarkCase] = $this->agedCase('RD-REMARK', $this->agent->id);
        [, $whatsAppCase] = $this->agedCase('RD-WA-MANUAL', $this->agent->id);

        $this->remark($remarkCase, RemarkOrigin::Manual, null, now()->subDay());
        $this->whatsApp($whatsAppCase, WhatsAppTemplateTriggerSource::Manual, now()->subHour());

        $report = app(ServiceCaseAutoCloseEngine::class)->run();

        $this->assertSame(0, $report->closed());
        $this->assertSame(IncidentStatus::Open, $remarkCase->fresh()->status);
        $this->assertSame(IncidentStatus::Open, $whatsAppCase->fresh()->status);
    }

    public function test_unassigned_case_closes_with_null_missed_by(): void
    {
        [, $incident] = $this->agedCase('RD-NONE', null);

        app(ServiceCaseAutoCloseEngine::class)->run();

        $attribution = ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->sole();
        $this->assertNull($attribution->missed_by_user_id);
        $this->assertSame(ServiceCaseAutoCloseRule::Idle7d, $attribution->rule_code);
        $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);
    }

    public function test_five_protected_exceptions_remain_open(): void
    {
        [, $refundCase] = $this->agedCase('RD-REFUND', $this->agent->id);
        RefundRequest::query()->create([
            'order_id' => $refundCase->order_record_id,
            'incident_id' => $refundCase->id,
            'reference_no' => 'RR-REFUND',
            'amount' => 100,
            'reason' => 'Pending refund.',
            'status' => RefundStatus::Pending,
            'requested_by' => $this->agent->id,
        ]);

        [$mintOrder, $mintCase] = $this->agedCase('RN121', $this->agent->id);
        OutboxEvent::query()->create([
            'idempotency_key' => 'statutory-service-mint:order:'.$mintOrder->id,
            'event_type' => ServiceStatutoryInvoiceMintOutboxWriter::EVENT_TYPE,
            'aggregate_type' => ServiceStatutoryInvoiceMintOutboxWriter::AGGREGATE_TYPE,
            'aggregate_id' => $mintOrder->id,
            'payload' => ['order_business_id' => 'RN121'],
            'status' => OutboxEventStatus::Failed,
            'attempts' => 1,
            'available_at' => now()->subDays(60),
        ]);

        [$hardwareOrder, $hardwareCase] = $this->agedCase('RD-HW', $this->agent->id);
        $this->nonTerminalFulfilment($hardwareOrder);

        [, $serialCase] = $this->agedCase('RD-SERIAL', $this->agent->id, ['serial_number' => 'UNKNOWN']);
        IncidentWaitingState::query()->create([
            'incident_id' => $serialCase->id,
            'waiting_reason' => WaitingReason::SerialNumber,
            'started_at' => now()->subDays(2),
            'reminder_policy_key' => 'serial_number_default',
            'created_by' => $this->agent->id,
            'updated_by' => $this->agent->id,
        ]);

        [, $holdCase] = $this->agedCase('RD-HOLD', $this->agent->id);
        BusinessHold::query()->create([
            'incident_id' => $holdCase->id,
            'hold_type' => BusinessHoldType::Refund,
            'activated_at' => now()->subDay(),
            'activated_by' => $this->agent->id,
        ]);

        $protection = app(ServiceCaseAutoCloseProtectionService::class);
        $this->assertContains(ServiceCaseAutoCloseProtectionService::BLOCK_REFUND, $protection->evaluate($refundCase)->blockers);
        $this->assertContains(ServiceCaseAutoCloseProtectionService::BLOCK_MINT, $protection->evaluate($mintCase)->blockers);
        $this->assertContains(ServiceCaseAutoCloseProtectionService::BLOCK_HARDWARE, $protection->evaluate($hardwareCase)->blockers);
        $this->assertContains(ServiceCaseAutoCloseProtectionService::BLOCK_SERIAL, $protection->evaluate($serialCase)->blockers);
        $this->assertContains(ServiceCaseAutoCloseProtectionService::BLOCK_HOLD, $protection->evaluate($holdCase)->blockers);

        $report = app(ServiceCaseAutoCloseEngine::class)->run();

        $this->assertSame(0, $report->closed());
        $this->assertSame(5, $report->protected);
        foreach ([$refundCase, $mintCase, $hardwareCase, $serialCase, $holdCase] as $incident) {
            $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
        }
        $this->assertSame(0, ServiceCaseClosureAttribution::query()->count());
    }

    public function test_reconciled_wallet_migration_does_not_block_closure(): void
    {
        [$order, $incident] = $this->agedCase('RD-WALLET', $this->agent->id);
        DB::table('central_wallet_refund_migrations')->insert([
            'id' => (string) Str::uuid(),
            'batch_id' => 'batch-reconciled',
            'refund_id' => 9001,
            'refund_reference' => 'RR-WALLET',
            'amount' => 10,
            'source_type' => 'refund_request',
            'source_reference' => 'wallet-source',
            'lane' => 'pilot',
            'status' => 'reconciled',
            'idempotency_key' => 'wallet-reconciled-'.$order->id,
            'order_number' => $order->order_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ServiceCaseAutoCloseEngine::class)->run();

        $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);
        $this->assertSame(
            ServiceCaseClosureSource::AutoClosedAgentMiss,
            ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->sole()->source,
        );
    }

    public function test_ambiguous_blocker_and_late_blocker_leave_the_case_open(): void
    {
        [, $ambiguous] = $this->agedCase('RD-AMBIG', $this->agent->id);
        $refund = RefundRequest::query()->create([
            'order_id' => $ambiguous->order_record_id,
            'incident_id' => $ambiguous->id,
            'reference_no' => 'RR-AMBIG',
            'amount' => 50,
            'reason' => 'Unknown status.',
            'status' => RefundStatus::Pending,
            'requested_by' => $this->agent->id,
        ]);
        DB::table('refund_requests')->where('id', $refund->id)->update(['status' => 'mystery']);

        [, $late] = $this->agedCase('RD-LATE', $this->agent->id);
        RefundRequest::query()->create([
            'order_id' => $late->order_record_id,
            'incident_id' => $late->id,
            'reference_no' => 'RR-LATE',
            'amount' => 50,
            'reason' => 'Appeared before close.',
            'status' => RefundStatus::PendingExecution,
            'requested_by' => $this->agent->id,
        ]);

        $decision = app(ServiceCaseAutoCloseProtectionService::class)->evaluate($ambiguous->fresh());
        $this->assertFalse($decision->reliable);

        $report = app(ServiceCaseAutoCloseEngine::class)->run();

        $this->assertSame(0, $report->closed());
        $this->assertSame(IncidentStatus::Open, $ambiguous->fresh()->status);
        $this->assertSame(IncidentStatus::Open, $late->fresh()->status);
        $this->assertSame(0, ServiceCaseClosureAttribution::query()->count());
    }

    /**
     * @param  array<string, mixed>  $orderOverrides
     * @return array{0: Order, 1: Incident}
     */
    private function agedCase(string $businessId, ?int $assigneeId = null, array $orderOverrides = []): array
    {
        [$order, $incident] = $this->openCase($this->agent, [
            'order_id' => $businessId,
            ...$orderOverrides,
        ], [
            'assigned_to_user_id' => $assigneeId,
        ]);

        DB::table('incidents')->where('id', $incident->id)->update([
            'created_at' => Carbon::parse('2026-11-01 12:00:00', 'Asia/Kolkata'),
            'updated_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
        ]);

        return [$order, $incident->fresh()];
    }

    private function schedule(Incident $incident, string $date, string $slot): void
    {
        SupportAppointment::query()->create([
            'incident_id' => $incident->id,
            'preferred_date' => $date,
            'preferred_time_slot' => $slot,
            'phone_number' => '9000000001',
            'normalized_phone' => '9000000001',
            'status' => SupportAppointmentStatus::Scheduled,
        ]);
    }

    private function remark(Incident $incident, RemarkOrigin $origin, ?string $systemSource, Carbon $at): void
    {
        $remark = Remark::query()->create([
            'user_id' => $this->agent->id,
            'remarkable_type' => $incident->getMorphClass(),
            'remarkable_id' => $incident->id,
            'body' => 'Activity note.',
            'metadata' => array_filter([
                'origin' => $origin->value,
                'system_source' => $systemSource,
            ]),
        ]);
        DB::table('remarks')->where('id', $remark->id)->update([
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function whatsApp(Incident $incident, WhatsAppTemplateTriggerSource $source, Carbon $at): void
    {
        WhatsAppTemplateDispatch::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $incident->order_record_id,
            'triggered_by_user_id' => $this->agent->id,
            'template_key' => 'case_update',
            'template_name' => 'case_update',
            'template_display_name' => 'Case update',
            'template_purpose' => 'Case update',
            'trigger_source' => $source,
            'status' => WhatsAppTemplateDispatchStatus::Sent,
            'dispatched_at' => $at,
        ]);
    }

    private function nonTerminalFulfilment(Order $order): void
    {
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->id,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:auto-close:'.$order->id,
            'payload_hash' => hash('sha256', 'auto-close-'.$order->id),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::Shipped,
            'support_order_id' => $order->id,
        ]);
    }
}
