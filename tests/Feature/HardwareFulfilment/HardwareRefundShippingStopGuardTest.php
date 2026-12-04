<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareWorkspaceFilter;
use App\Enums\HardwareWorkspaceScope;
use App\Enums\RefundStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\ChannelSkuMap;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\HardwareFulfilmentSerial;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareDashboardWorkspace;
use App\Services\HardwareFulfilment\HardwareExternalShipmentService;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareFulfilmentInvoiceService;
use App\Services\HardwareFulfilment\HardwareFulfilmentRefundGuard;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkQueue;
use App\Services\HardwareFulfilment\HardwareNeedsActionSqlQuery;
use App\Services\HardwareFulfilment\HardwareSerialAllocationService;
use App\Services\HardwareFulfilment\HardwareShipmentDocumentsService;
use App\Services\HardwareFulfilment\HardwareShipmentService;
use App\Services\RefundRequestService;
use App\Services\Refunds\HardwareOrderRefundCaseGate;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HardwareRefundShippingStopGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
        $this->seedSerializedMap();
    }

    public function test_preshipment_cancelled_and_blocking_refunds_leave_actionable_queues(): void
    {
        $control = $this->fulfilment('RBP-LIVE', HardwareFulfilmentState::ReadyForFulfilment);
        $cancelledAwaiting = $this->fulfilment('RBP1560', HardwareFulfilmentState::CancelledPreShipment);
        $cancelledUnmapped = $this->fulfilment('RBP1870', HardwareFulfilmentState::CancelledPreShipment, mapped: false);
        $cancelledAwb = $this->fulfilment('RBP-AWB', HardwareFulfilmentState::CancelledPreShipment, invoice: true, bound: true, serial: true);
        $pendingOpen = $this->fulfilment('RBP-PENDING', HardwareFulfilmentState::ReadyForFulfilment);
        $rejectedOpen = $this->fulfilment('RBP-REJECTED', HardwareFulfilmentState::ReadyForFulfilment);

        $this->seedRefund($cancelledAwaiting, RefundStatus::Pending, 'REF-P12-1560');
        $this->seedRefund($cancelledAwb, RefundStatus::Pending, 'REF-P12-AWB');
        $this->seedRefund($pendingOpen, RefundStatus::PendingExecution, 'REF-P12-OPEN');
        $this->seedRefund($rejectedOpen, RefundStatus::Rejected, 'REF-P12-REJ');

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $sql = app(HardwareNeedsActionSqlQuery::class);
        $counts = $sql->filterCounts($from, $to);

        $this->assertSame(2, $counts[HardwareWorkspaceFilter::AwaitingSerial->value]);
        $this->assertSame(2, $counts[HardwareWorkspaceFilter::NeedsAction->value]);
        $this->assertSame(0, $counts[HardwareWorkspaceFilter::MappingRequired->value]);
        $this->assertSame(0, $counts[HardwareWorkspaceFilter::AwbPending->value]);

        $needs = $sql->page(HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::NeedsAction, $from, $to, '', 1, 50);
        $awaiting = $sql->page(HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::AwaitingSerial, $from, $to, '', 1, 50);
        $mapping = $sql->page(HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::MappingRequired, $from, $to, '', 1, 50);
        $awb = $sql->page(HardwareWorkspaceScope::Active, HardwareWorkspaceFilter::AwbPending, $from, $to, '', 1, 50);

        foreach ([$cancelledAwaiting, $cancelledUnmapped, $cancelledAwb, $pendingOpen] as $hidden) {
            $id = (int) $hidden->id;
            $this->assertNotContains($id, $needs['fulfilment_ids']);
            $this->assertNotContains($id, $awaiting['fulfilment_ids']);
            $this->assertNotContains($id, $mapping['fulfilment_ids']);
            $this->assertNotContains($id, $awb['fulfilment_ids']);
        }

        $this->assertContains((int) $control->id, $needs['fulfilment_ids']);
        $this->assertContains((int) $rejectedOpen->id, $awaiting['fulfilment_ids']);

        $stuck = app(HardwareDashboardWorkspace::class)->stuckOrderSummary();
        $this->assertSame(2, $stuck['needs_action_total']);
        $this->assertSame(2, app(HardwareFulfilmentWorkQueue::class)->workspaceTotal($from, $to));
    }

    public function test_forward_fulfilment_actions_fail_closed_for_blocking_refunds(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $statuses = [
            RefundStatus::Pending,
            RefundStatus::Approved,
            RefundStatus::PendingExecution,
            RefundStatus::Completed,
            RefundStatus::Closed,
        ];

        foreach ($statuses as $status) {
            $fulfilment = $this->fulfilment('RBP-'.$status->value, HardwareFulfilmentState::ReadyForFulfilment);
            $refund = $this->seedRefund($fulfilment, $status, 'REF-'.$status->value);
            $before = $this->writeCounts();

            foreach ([
                fn () => app(HardwareSerialAllocationService::class)->allocate($fulfilment, [], $actor),
                fn () => app(HardwareFulfilmentInvoiceService::class)->issueInvoice($fulfilment, $actor),
                fn () => app(HardwareShipmentService::class)->createShipment($fulfilment, $actor),
                fn () => app(HardwareShipmentService::class)->assignAwb($fulfilment, $actor),
                fn () => app(HardwareShipmentDocumentsService::class)->requestPickup($fulfilment, $actor),
            ] as $action) {
                try {
                    $action();
                    $this->fail('Forward action was not blocked for '.$status->value);
                } catch (ValidationException $exception) {
                    $message = $exception->errors()['fulfilment'][0] ?? '';
                    $this->assertStringContainsString($refund->reference_no, $message);
                    $this->assertStringContainsString($status->value, $message);
                }
            }

            $this->assertSame($before, $this->writeCounts());
            $this->assertSame(HardwareFulfilmentState::ReadyForFulfilment, $fulfilment->fresh()->state);
        }

        $external = $this->fulfilment('RBP-EXT', HardwareFulfilmentState::InvoiceIssued);
        $externalRefund = $this->seedRefund($external, RefundStatus::Pending, 'REF-EXT');
        $beforeExternal = $this->writeCounts();
        try {
            app(HardwareExternalShipmentService::class)->recordShipment($external, 'delhivery', 'Delhivery', 'AWB-EXT');
            $this->fail('External shipment was not blocked.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($externalRefund->reference_no, $exception->errors()['fulfilment'][0]);
        }
        $this->assertSame($beforeExternal, $this->writeCounts());
    }

    public function test_preshipment_cancellation_blocks_forward_action_and_still_allows_cancel_transition(): void
    {
        $cancelled = $this->fulfilment('RBP-CANCELLED', HardwareFulfilmentState::CancelledPreShipment);
        $before = $this->writeCounts();

        try {
            app(HardwareSerialAllocationService::class)->allocate(
                $cancelled,
                [],
                User::factory()->create(['is_active' => true]),
            );
            $this->fail('Allocation was not blocked by pre-shipment cancellation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('pre-shipment cancellation', $exception->errors()['fulfilment'][0]);
        }

        $this->assertSame($before, $this->writeCounts());

        $open = $this->fulfilment('RBP-PSC', HardwareFulfilmentState::ReadyForFulfilment);
        $open->commerceOrder->forceFill(['hardware_fulfilment_blocked_at' => now()])->save();

        $updated = app(HardwareFulfilmentWorkflowService::class)->transition(
            $open->fresh(),
            HardwareFulfilmentState::CancelledPreShipment,
            payload: ['reason' => 'pre_shipment_cancellation'],
        );

        $this->assertSame(HardwareFulfilmentState::CancelledPreShipment, $updated->state);
    }

    public function test_rejected_and_revoked_refunds_do_not_block_uncancelled_fulfilment(): void
    {
        foreach ([RefundStatus::Rejected, RefundStatus::Revoked] as $status) {
            $fulfilment = $this->fulfilment('RBP-'.$status->value, HardwareFulfilmentState::ReadyForFulfilment);
            $this->seedRefund($fulfilment, $status, 'REF-'.$status->value);

            HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment->fresh());

            $updated = app(HardwareFulfilmentWorkflowService::class)->transition(
                $fulfilment->fresh(),
                HardwareFulfilmentState::SerialsAllocated,
            );

            $this->assertSame(HardwareFulfilmentState::SerialsAllocated, $updated->state);
        }
    }

    public function test_standalone_unshipped_hardware_refund_requires_pre_shipment_cancellation(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $fulfilment = $this->fulfilment('RBP4400', HardwareFulfilmentState::ReadyForFulfilment);
        $order = $fulfilment->supportOrder;

        try {
            app(RefundRequestService::class)->create($agent, $this->refundPayload($order), request());
            $this->fail('Standalone unshipped hardware refund was created.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Pre-Shipment Cancellation', $exception->errors()['order_id'][0]);
        }

        $this->assertSame(0, RefundRequest::query()->count());

        $created = app(RefundRequestService::class)->create($agent, $this->refundPayload($order, [
            'hardware_refund_gate_bypass' => HardwareOrderRefundCaseGate::BYPASS_PRE_SHIPMENT_CANCELLATION,
        ]), request());

        $this->assertSame($order->id, $created->order_id);
    }

    public function test_shipped_hardware_refund_succeeds(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $fulfilment = $this->fulfilment('RBP4401', HardwareFulfilmentState::Shipped);
        $order = $fulfilment->supportOrder;
        $order->forceFill(['payment_amount' => 1500])->save();

        $created = app(RefundRequestService::class)->create($agent, $this->refundPayload($order), request());

        $this->assertSame($order->id, $created->order_id);
        $this->assertSame(RefundStatus::Pending, $created->status);
    }

    public function test_service_order_refunds_remain_allowed(): void
    {
        $agent = User::factory()->create(['is_active' => true]);

        foreach (['RD4402', 'RDS4402', 'RB4402', 'RN4402'] as $orderId) {
            $order = Order::query()->create([
                'order_id' => $orderId,
                'status' => 'active',
                'payment_amount' => 1500,
                'created_by' => $agent->id,
            ]);

            $created = app(RefundRequestService::class)->create($agent, $this->refundPayload($order), request());
            $this->assertSame($order->id, $created->order_id);
        }

        $this->assertSame(4, RefundRequest::query()->count());
    }

    private function seedSerializedMap(): void
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'RBMFS110L1',
            'name' => 'MFS110',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 2549,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        ChannelSkuMap::query()->create([
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'model_id' => 946,
            'inventory_product_id' => $product->id,
            'catalog_sku' => 'RBMFS110L1',
            'channel_sku' => '946',
        ]);
    }

    private function fulfilment(
        string $sourceId,
        HardwareFulfilmentState $state,
        bool $mapped = true,
        bool $invoice = false,
        bool $bound = false,
        bool $serial = false,
    ): HardwareFulfilment {
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'MFS',
            'status' => 'active',
            'customer_name' => 'Buyer',
            'payment_amount' => 1500,
            'cashfree_payment_id' => 'cf_'.$sourceId,
            'created_by' => $creator->id,
        ]);

        $invoiceModel = null;
        if ($invoice) {
            $invoiceModel = StatutoryInvoice::query()->create([
                'invoice_number' => 'INV-'.$sourceId,
                'document_type' => 'tax_invoice',
                'status' => 'issued',
                'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
                'source_type' => 'commerce_order',
                'source_id' => $sourceId,
                'idempotency_key' => 'invoice:'.$sourceId,
                'invoice_value' => 1500,
                'issued_at' => now(),
            ]);
        }

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => 'Buyer',
            'received_at' => now(),
            'ordered_at' => now(),
            'support_order_id' => $order->id,
            'statutory_invoice_id' => $invoiceModel?->id,
        ]);
        $item = CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => 'RBMFS110L1',
            'catalog_sku' => 'MFS',
            'model_id' => $mapped ? 946 : 99999,
            'shipping_line_kind' => HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND,
            'requires_shipping' => true,
            'description' => 'MFS',
            'qty' => 1,
            'unit_price' => 1500,
            'gst_percentage' => 18,
            'taxable_value' => 1271.19,
            'tax_total' => 228.81,
            'line_total' => 1500,
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => $state,
            'support_order_id' => $order->id,
            'statutory_invoice_id' => $invoiceModel?->id,
            'ingested_at' => now(),
        ]);

        if ($serial) {
            HardwareFulfilmentSerial::query()->create([
                'hardware_fulfilment_id' => $fulfilment->id,
                'commerce_order_item_id' => $item->id,
                'line_no' => 1,
                'position' => 1,
                'serial_number' => 'SN-'.$sourceId,
                'status' => HardwareFulfilmentSerialStatus::Allocated,
                'allocated_at' => now(),
            ]);
        }

        if ($bound) {
            $shipment = Shipment::query()->create([
                'shipment_no' => 'HW-'.$sourceId,
                'idempotency_key' => 'ship:'.$sourceId,
                'correlation_id' => (string) Str::uuid(),
                'commerce_order_id' => $commerce->id,
                'hardware_fulfilment_id' => $fulfilment->id,
                'provider' => 'shiprocket',
                'status' => ShipmentStatus::Created,
                'external_order_id' => 'ext-'.$sourceId,
                'external_shipment_id' => 'shp-'.$sourceId,
            ]);
            $fulfilment->forceFill(['shipment_id' => $shipment->id])->save();
        }

        $fulfilment->setRelation('supportOrder', $order);

        return $fulfilment->fresh(['supportOrder', 'commerceOrder']);
    }

    private function seedRefund(HardwareFulfilment $fulfilment, RefundStatus $status, string $reference): RefundRequest
    {
        $actor = User::factory()->create(['is_active' => true]);

        return RefundRequest::query()->create([
            'order_id' => $fulfilment->support_order_id,
            'reference_no' => $reference,
            'amount' => 100,
            'reason' => 'P12 hardware refund shipping stop.',
            'status' => $status,
            'requested_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function refundPayload(Order $order, array $extra = []): array
    {
        return array_merge([
            'order_id' => $order->id,
            'amount' => 1500,
            'reason' => 'Customer returned device within warranty period.',
            'remarks' => 'Operator refund.',
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
        ], $extra);
    }

    /**
     * @return array{serials: int, shipments: int, invoices: int, events: int}
     */
    private function writeCounts(): array
    {
        return [
            'serials' => HardwareFulfilmentSerial::query()->count(),
            'shipments' => Shipment::query()->count(),
            'invoices' => StatutoryInvoice::query()->count(),
            'events' => HardwareFulfilmentEvent::query()->count(),
        ];
    }
}
