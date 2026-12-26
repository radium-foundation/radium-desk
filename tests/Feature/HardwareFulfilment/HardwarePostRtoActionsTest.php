<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareWorkspaceFilter;
use App\Enums\HardwareWorkspaceScope;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InventorySerialStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\AuditLog;
use App\Models\ChannelSkuMap;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\InventorySerial;
use App\Models\InventoryStockBalance;
use App\Models\InventoryUserBranch;
use App\Models\Order;
use App\Models\Remark;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Enums\HardwareFulfilmentOperationalStage;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalClassifier;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareNeedsActionSqlQuery;
use App\Services\HardwareFulfilment\HardwareShipmentEligibility;
use App\Services\HardwareFulfilment\HardwarePostRtoNoReshipCloseService;
use App\Services\HardwareFulfilment\HardwarePostRtoReplacementCloseService;
use App\Services\Inventory\InventoryStockService;
use App\Support\Inventory\InventorySerialNumber;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HardwarePostRtoActionsTest extends TestCase
{
    use RefreshDatabase;

    private InventoryBranch $branch;

    private InventoryProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi retail',
            'is_active' => true,
        ]);
        $this->product = InventoryProduct::query()->create([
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
            'channel_sku' => '946',
            'catalog_sku' => 'MFS110',
            'model_id' => 946,
            'inventory_product_id' => $this->product->id,
        ]);
    }

    public function test_replacement_close_happy_path_deducts_stock_preserves_invoice_serials_and_leaves_needs_action(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->releasedRtoFixture('RBP3007');
        $invoiceSerials = ['SN-ORIG-RBP3007'];
        $fixture['fulfilment']->forceFill([
            'metadata' => array_merge($fixture['fulfilment']->metadata ?? [], [
                'invoice_serials' => $invoiceSerials,
                'invoice_serials_locked_at' => now()->toIso8601String(),
            ]),
        ])->save();

        $replacement = InventorySerialNumber::normalize('SN-REPL-RBP3007');
        app(InventoryStockService::class)->stockInSerialized($this->product, $this->branch, [$replacement], $operator);
        $availableBefore = $this->availableQty();

        $this->assertSame(1, $this->awaitingSerialCount($fixture['fulfilment']->source_id));

        $this->actingAs($operator)
            ->get(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->assertOk()
            ->assertSee('Allocate Replacement Serial & Close')
            ->assertSee('Close RTO — No Reship');

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.replacement-close', $fixture['fulfilment']), [
                'replacement_serial' => $replacement,
                'note' => '2nd replacement serial sent manually',
                'confirm_replacement' => '1',
            ])
            ->assertOk();

        $fulfilment = $fixture['fulfilment']->fresh();
        $this->assertSame(HardwareFulfilmentState::RtoReplacementClosed, $fulfilment->state);
        $this->assertSame($invoiceSerials, $fulfilment->metadata['invoice_serials'] ?? []);
        $this->assertSame('replacement_allocated', $fulfilment->metadata['post_rto_resolution'] ?? '');
        $this->assertSame($replacement, $fulfilment->metadata['replacement_serial'] ?? '');
        $this->assertSame($availableBefore - 1, $this->availableQty());

        $movement = InventoryMovement::query()->where('notes', 'hardware_post_rto_replacement:'.$fulfilment->id)->first();
        $this->assertNotNull($movement);
        $this->assertSame(InventoryMovementType::Sale, $movement->type);

        $this->assertSame(0, $this->awaitingSerialCount($fixture['fulfilment']->source_id));
        $this->assertNotNull(AuditLog::query()->where('event', HardwarePostRtoReplacementCloseService::AUDIT_EVENT)->first());
    }

    public function test_replacement_close_syncs_support_order_serial_product_and_open_case_remark(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->releasedRtoFixture('RBP-SUPPORT-SYNC');
        $support = Order::query()->where('order_id', 'RBP-SUPPORT-SYNC')->firstOrFail();
        $support->forceFill([
            'product_name' => null,
            'device_model' => null,
            'serial_number' => InventorySerialNumber::normalize('SN-RBP-SUPPORT-SYNC'),
        ])->save();

        $incident = Incident::query()->create([
            'order_id' => $support->id,
            'order_record_id' => $support->id,
            'reference_no' => 'SC-HW-SYNC',
            'category' => 'General',
            'source' => IncidentSource::Internal,
            'title' => 'Hardware support sync',
            'description' => 'Open case',
            'status' => IncidentStatus::Open,
            'created_by' => $operator->id,
            'updated_by' => $operator->id,
        ]);

        $replacement = InventorySerialNumber::normalize('SN-REPL-RBP-SUPPORT-SYNC');
        app(InventoryStockService::class)->stockInSerialized($this->product, $this->branch, [$replacement], $operator);

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.replacement-close', $fixture['fulfilment']), [
                'replacement_serial' => $replacement,
                'confirm_replacement' => '1',
            ])
            ->assertOk();

        $support = $support->fresh();
        $this->assertSame($replacement, $support->serial_number);
        $this->assertSame('MFS110', $support->product_name);
        $this->assertSame('MFS 110', $support->device_model);
        $this->assertSame(
            1,
            Remark::query()
                ->where('remarkable_id', $incident->id)
                ->where('body', 'like', 'Post-RTO replacement serial '.$replacement.'%')
                ->count(),
        );
    }

    public function test_replacement_close_rejects_non_rto_and_wrong_serial(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->postRtoCandidateFixture('RBP-NONRTO', [
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'provider_track_status' => 'Delivered',
            'last_scan_activity' => 'Delivered',
        ], releaseViaApi: false);

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.replacement-close', $fixture['fulfilment']), [
                'replacement_serial' => 'SN-MISSING',
                'confirm_replacement' => '1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fulfilment');

        $otherProduct = InventoryProduct::query()->create([
            'sku' => 'OTHER-SKU',
            'name' => 'Other',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        $wrongSerial = InventorySerialNumber::normalize('SN-WRONG-SKU');
        app(InventoryStockService::class)->stockInSerialized($otherProduct, $this->branch, [$wrongSerial], $operator);

        $rto = $this->releasedRtoFixture('RBP-WRONGSKU');
        $wrongSkuResponse = $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.replacement-close', $rto['fulfilment']), [
                'replacement_serial' => $wrongSerial,
                'confirm_replacement' => '1',
            ])
            ->assertUnprocessable();
        $wrongSkuErrors = array_keys($wrongSkuResponse->json('errors') ?? []);
        $this->assertTrue(
            in_array('replacement_serial', $wrongSkuErrors, true) || in_array('serials', $wrongSkuErrors, true),
        );
    }

    public function test_double_close_is_rejected(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->releasedRtoFixture('RBP-DBL');
        $replacement = InventorySerialNumber::normalize('SN-REPL-RBP-DBL');
        app(InventoryStockService::class)->stockInSerialized($this->product, $this->branch, [$replacement], $operator);

        $payload = [
            'replacement_serial' => $replacement,
            'confirm_replacement' => '1',
        ];

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.replacement-close', $fixture['fulfilment']), $payload)
            ->assertOk();

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.replacement-close', $fixture['fulfilment']), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fulfilment');
    }

    public function test_no_reship_close_creates_system_remark_on_linked_service_case(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->releasedRtoFixture('RBP-NO-RESHIP-REMARK');
        $support = Order::query()->where('order_id', 'RBP-NO-RESHIP-REMARK')->firstOrFail();
        $incident = Incident::query()->create([
            'order_id' => $support->id,
            'order_record_id' => $support->id,
            'reference_no' => 'SC-NO-RESHIP',
            'category' => 'General',
            'source' => IncidentSource::Internal,
            'title' => 'RTO no reship',
            'description' => 'Open case',
            'status' => IncidentStatus::Open,
            'created_by' => $operator->id,
            'updated_by' => $operator->id,
        ]);

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.no-reship-close', $fixture['fulfilment']), [
                'close_reason' => 'Refunded / No reship',
                'confirm_no_reship' => '1',
            ])
            ->assertOk();

        $this->assertSame(
            1,
            Remark::query()
                ->where('remarkable_id', $incident->id)
                ->where('body', 'like', 'RTO closed without reship: Refunded / No reship%')
                ->count(),
        );
    }

    public function test_released_rto_fulfilment_shows_post_rto_pending_not_awaiting_serial(): void
    {
        $fixture = $this->releasedRtoFixture('RBP-OPS-POST-RTO');
        $ready = app(HardwareShipmentEligibility::class)->inspect($fixture['fulfilment']);
        $row = app(HardwareFulfilmentOperationalClassifier::class)->fromFulfilment($fixture['fulfilment'], $ready);

        $this->assertSame(HardwareFulfilmentOperationalStage::BlockedReview, $row->stage);
        $this->assertSame('Post-RTO Pending', $row->statusLabel);
        $this->assertSame('Post-RTO Action', $row->nextAction);
        $this->assertNotSame('Awaiting Serial', $row->statusLabel);
        $this->assertNotSame('Allocate Serial', $row->nextAction);
    }

    public function test_no_reship_close_happy_path_leaves_stock_and_requires_reason(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->releasedRtoFixture('RBP2591');
        $availableBefore = $this->availableQty();

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.no-reship-close', $fixture['fulfilment']), [
                'confirm_no_reship' => '1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('close_reason');

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.no-reship-close', $fixture['fulfilment']), [
                'close_reason' => 'Refunded / No reship',
                'confirm_no_reship' => '1',
            ])
            ->assertOk();

        $fulfilment = $fixture['fulfilment']->fresh();
        $this->assertSame(HardwareFulfilmentState::RtoClosedNoReship, $fulfilment->state);
        $this->assertSame('closed_no_reship', $fulfilment->metadata['post_rto_resolution'] ?? '');
        $this->assertSame('Refunded / No reship', $fulfilment->metadata['close_reason'] ?? '');
        $this->assertSame($availableBefore, $this->availableQty());
        $this->assertSame(0, $this->awaitingSerialCount($fixture['fulfilment']->source_id));
        $this->assertNotNull(AuditLog::query()->where('event', HardwarePostRtoNoReshipCloseService::AUDIT_EVENT)->first());
    }

    public function test_subsequent_forward_allocation_is_blocked_after_no_reship_close(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->releasedRtoFixture('RBP-BLOCK');
        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.post-rto.no-reship-close', $fixture['fulfilment']), [
                'close_reason' => 'Customer cancelled post-RTO',
                'confirm_no_reship' => '1',
            ])
            ->assertOk();

        $serial = InventorySerialNumber::normalize('SN-FAIL-RBP-BLOCK');
        app(InventoryStockService::class)->stockInSerialized($this->product, $this->branch, [$serial], $operator);

        $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.serials.store', $fixture['fulfilment']->fresh()), [
                'serials' => [$serial],
            ])
            ->assertUnprocessable();
    }

    private function hardwareOperator(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $user->givePermissionTo(RolePermissionSeeder::PERMISSION_HARDWARE_FULFILMENT_OPERATE);
        InventoryUserBranch::query()->create([
            'user_id' => $user->id,
            'branch_id' => $this->branch->id,
        ]);

        return $user;
    }

    private function adminActor(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        InventoryUserBranch::query()->create([
            'user_id' => $user->id,
            'branch_id' => $this->branch->id,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $shipmentOverrides
     * @return array{fulfilment: HardwareFulfilment, row: HardwareFulfilmentSerial}
     */
    private function releasedRtoFixture(string $sourceId, array $shipmentOverrides = []): array
    {
        return $this->postRtoCandidateFixture($sourceId, $shipmentOverrides, releaseViaApi: true);
    }

    /**
     * @param  array<string, mixed>  $shipmentOverrides
     * @return array{fulfilment: HardwareFulfilment, row: HardwareFulfilmentSerial}
     */
    private function postRtoCandidateFixture(
        string $sourceId,
        array $shipmentOverrides = [],
        bool $releaseViaApi = true,
    ): array {
        $admin = $this->adminActor();
        $support = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'MFS110',
            'status' => 'active',
            'customer_name' => 'Buyer',
            'payment_amount' => 2549,
            'created_by' => $admin->id,
        ]);
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-'.$sourceId,
            'document_type' => 'tax_invoice',
            'status' => 'issued',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'invoice:'.$sourceId,
            'invoice_value' => 2549,
            'taxable_value' => 2160.17,
            'tax_total' => 388.83,
            'issued_at' => now(),
        ]);
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:test:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::Invoiced,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => 'Buyer',
            'received_at' => now(),
            'ordered_at' => now(),
            'support_order_id' => $support->id,
            'statutory_invoice_id' => $invoice->id,
        ]);
        $item = CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => 'RBMFS110L1',
            'catalog_sku' => 'MFS110',
            'model_id' => 946,
            'shipping_line_kind' => 'physical_merchandise',
            'requires_shipping' => true,
            'description' => 'MFS110',
            'qty' => 1,
            'unit_price' => 2549,
            'gst_percentage' => 18,
            'taxable_value' => 2160.17,
            'tax_total' => 388.83,
            'line_total' => 2549,
        ]);

        $serialNumber = InventorySerialNumber::normalize('SN-'.$sourceId);
        app(InventoryStockService::class)->stockInSerialized($this->product, $this->branch, [$serialNumber], $admin);
        $serial = InventorySerial::query()->where('serial_number', $serialNumber)->firstOrFail();
        app(InventoryStockService::class)->markSerialSold($serial, $this->branch);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'support_order_id' => $support->id,
            'statutory_invoice_id' => $invoice->id,
            'fulfilment_branch_id' => $this->branch->id,
            'ingested_at' => now(),
            'awb_assigned_at' => now(),
            'awb' => 'AWB-'.$sourceId,
        ]);
        $row = HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'commerce_order_item_id' => $item->id,
            'line_no' => 1,
            'position' => 1,
            'inventory_serial_id' => $serial->id,
            'serial_number' => $serialNumber,
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $shipment = Shipment::query()->create(array_merge([
            'shipment_no' => 'HW-'.$sourceId,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'order-'.$sourceId,
            'external_shipment_id' => 'ship-'.$sourceId,
            'idempotency_key' => 'ship:'.$sourceId,
            'correlation_id' => $sourceId.'-corr',
            'awb' => 'AWB-'.$sourceId,
            'provider_track_normalized' => ShiprocketTrackNormalized::Rto->value,
            'provider_track_status' => 'RTO Delivered',
            'last_scan_activity' => 'RTO Delivered',
        ], $shipmentOverrides));
        $fulfilment->forceFill(['shipment_id' => $shipment->id])->save();

        if ($releaseViaApi) {
            $this->actingAs($admin)
                ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $fulfilment), [
                    'releases' => [$row->id => 'available'],
                    'reason' => 'RTO unit received.',
                    'confirm_release' => '1',
                ])
                ->assertOk();
        } else {
            $row->forceFill(['status' => HardwareFulfilmentSerialStatus::Released])->save();
            $serial->forceFill(['status' => InventorySerialStatus::Available])->save();
        }

        return [
            'fulfilment' => $fulfilment->fresh(['commerceOrder.items', 'serials', 'shipment']),
            'row' => $row->fresh(),
        ];
    }

    private function awaitingSerialCount(string $sourceId): int
    {
        $sql = app(HardwareNeedsActionSqlQuery::class);
        $from = Carbon::parse('2000-01-01', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE)->startOfDay();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE)->endOfDay();
        $page = $sql->page(
            HardwareWorkspaceScope::Active,
            HardwareWorkspaceFilter::AwaitingSerial,
            $from,
            $to,
            $sourceId,
            1,
            50,
        );

        return count($page['fulfilment_ids']);
    }

    private function availableQty(): int
    {
        return (int) InventoryStockBalance::query()
            ->where('product_id', $this->product->id)
            ->where('branch_id', $this->branch->id)
            ->value('available_qty');
    }
}
