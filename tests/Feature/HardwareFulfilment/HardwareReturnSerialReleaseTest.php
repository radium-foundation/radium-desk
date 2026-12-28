<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InventorySerialStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\FinanceJournal;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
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
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseService;
use App\Services\Inventory\InventoryStockService;
use App\Support\HardwareFulfilment\HardwareFulfilmentCustomer360Presenter;
use App\Support\Inventory\InventorySerialNumber;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HardwareReturnSerialReleaseTest extends TestCase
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
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function releaseActors(): array
    {
        return [
            'admin available' => [RolePermissionSeeder::ROLE_ADMIN, 'available', InventorySerialStatus::Available->value],
            'admin damaged' => [RolePermissionSeeder::ROLE_ADMIN, 'damaged', InventorySerialStatus::Damaged->value],
            'admin lost in transit' => [RolePermissionSeeder::ROLE_ADMIN, 'lost_in_transit', InventorySerialStatus::Damaged->value],
            'superadmin available' => [RolePermissionSeeder::ROLE_SUPERADMIN, 'available', InventorySerialStatus::Available->value],
            'superadmin damaged' => [RolePermissionSeeder::ROLE_SUPERADMIN, 'damaged', InventorySerialStatus::Damaged->value],
            'superadmin lost in transit' => [RolePermissionSeeder::ROLE_SUPERADMIN, 'lost_in_transit', InventorySerialStatus::Damaged->value],
        ];
    }

    #[DataProvider('releaseActors')]
    public function test_admin_roles_release_return_serial_without_touching_gst_invoice(string $role, string $disposition, string $expectedStatus): void
    {
        $this->assertLessThanOrEqual(50, strlen(HardwareReturnSerialReleaseService::AUDIT_EVENT));

        $actor = $this->userWithRole($role);
        $fixture = $this->fixture('RBP'.$role.$disposition, [
            'provider_track_status' => 'Undelivered-AT DESTINATION HUB',
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'last_scan_activity' => 'Undelivered-AT DESTINATION HUB',
            'awb' => 'AWB-'.$role.'-'.$disposition,
        ]);
        $invoiceBefore = $this->invoiceSnapshot($fixture['invoice']);
        $availableBefore = $this->availableQty();
        $journalCount = FinanceJournal::query()->count();

        $this->actingAs($actor)
            ->get(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->assertOk()
            ->assertSee('Receive Return / Release Serial');

        $this->actingAs($actor)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $fixture['fulfilment']), [
                'releases' => [
                    $fixture['row']->id => $disposition,
                ],
                'reason' => 'Unit received from courier.',
                'confirm_release' => '1',
            ])
            ->assertOk();

        $fixture['row']->refresh();
        $fixture['serial']->refresh();
        $fixture['fulfilment']->refresh();
        $fixture['invoice']->refresh();

        $this->assertSame(HardwareFulfilmentSerialStatus::Released, $fixture['row']->status);
        $this->assertSame($expectedStatus, $fixture['serial']->status->value);
        $this->assertSame($fixture['fulfilment']->state, HardwareFulfilmentState::Shipped);
        $this->assertSame($invoiceBefore, $this->invoiceSnapshot($fixture['invoice']));
        $this->assertSame($journalCount, FinanceJournal::query()->count());

        $movement = InventoryMovement::query()->where('serial_id', $fixture['serial']->id)->latest('id')->first();
        $this->assertNotNull($movement);
        $this->assertSame(InventorySerialStatus::Sold->value, $movement->from_status);
        $this->assertSame($expectedStatus, $movement->to_status);
        if ($disposition === 'available') {
            $this->assertSame(InventoryMovementType::Return, $movement->type);
            $this->assertSame(1, $movement->qty);
            $this->assertSame($availableBefore + 1, $this->availableQty());
        } else {
            $this->assertSame(InventoryMovementType::Adjustment, $movement->type);
            $this->assertSame(0, $movement->qty);
            $this->assertSame($availableBefore, $this->availableQty());
        }
        $this->assertStringContainsString('Order '.$fixture['fulfilment']->source_id, (string) $movement->notes);
        $this->assertStringNotContainsString('hardware_return_release:', (string) $movement->notes);
        if ($disposition === 'available') {
            $this->assertStringContainsString('Returned to stock', (string) $movement->notes);
        } else {
            $this->assertStringContainsString('Quarantined', (string) $movement->notes);
        }
        if ($disposition === 'lost_in_transit') {
            $this->assertStringContainsString('Lost in Transit', (string) $movement->notes);
        }

        $audit = AuditLog::query()->where('event', HardwareReturnSerialReleaseService::AUDIT_EVENT)->first();
        $this->assertNotNull($audit);
        $this->assertLessThanOrEqual(50, strlen((string) $audit->event));
        $this->assertSame($actor->id, $audit->user_id);
        $this->assertSame($fixture['fulfilment']->id, (int) $audit->auditable_id);

        $event = HardwareFulfilmentEvent::query()
            ->where('hardware_fulfilment_id', $fixture['fulfilment']->id)
            ->latest('id')
            ->first();
        $this->assertSame(HardwareReturnSerialReleaseService::EVENT_REASON, $event?->payload['reason'] ?? null);
        $this->assertSame($actor->id, (int) ($event?->payload['actor_user_id'] ?? 0));
        $this->assertSame('Unit received from courier.', $event?->payload['note'] ?? null);
    }

    public function test_rto_release_creates_system_remark_on_linked_service_case(): void
    {
        $actor = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $fixture = $this->fixture('RBP-REMARK-SC', [
            'provider_track_status' => 'RTO Delivered',
            'provider_track_normalized' => ShiprocketTrackNormalized::Rto->value,
            'last_scan_activity' => 'RTO Delivered',
            'awb' => 'AWB-REMARK-SC',
        ]);
        $incident = Incident::query()->create([
            'order_id' => $fixture['order']->id,
            'order_record_id' => $fixture['order']->id,
            'reference_no' => 'SC87289-TEST',
            'category' => 'Hardware',
            'source' => IncidentSource::Internal,
            'title' => 'RTO follow-up',
            'description' => 'Open hardware case',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->actingAs($actor)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $fixture['fulfilment']), [
                'releases' => [
                    $fixture['row']->id => 'available',
                ],
                'reason' => 'RTO unit received at hub.',
                'confirm_release' => '1',
            ])
            ->assertOk();

        $remark = Remark::query()
            ->where('remarkable_id', $incident->id)
            ->where('body', 'like', 'RTO return received.%')
            ->first();

        $this->assertNotNull($remark);
        $this->assertStringContainsString('available', (string) $remark->body);
        $this->assertStringContainsString('RTO unit received at hub.', (string) $remark->body);
    }

    public function test_second_release_is_rejected_and_does_not_restock_again(): void
    {
        $actor = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $fixture = $this->fixture('RBP-DOUBLE', [
            'provider_track_status' => 'RTO Delivered',
            'provider_track_normalized' => ShiprocketTrackNormalized::Rto->value,
            'last_scan_activity' => 'RTO Delivered',
            'awb' => 'AWB-DOUBLE',
        ]);
        $payload = [
            'releases' => [
                $fixture['row']->id => 'available',
            ],
            'reason' => 'First receipt.',
            'confirm_release' => '1',
        ];

        $this->actingAs($actor)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $fixture['fulfilment']), $payload)
            ->assertOk();

        $available = $this->availableQty();

        $this->actingAs($actor)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $fixture['fulfilment']), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('serials');

        $this->assertSame($available, $this->availableQty());
        $this->assertSame(1, InventoryMovement::query()->where('serial_id', $fixture['serial']->id)->where('type', InventoryMovementType::Return->value)->count());
        $this->assertSame(InventorySerialStatus::Available, $fixture['serial']->fresh()->status);
    }

    public function test_non_admin_is_forbidden_and_customer_delivery_stays_locked(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $hardware = $this->userWithRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $undelivered = $this->fixture('RBP-AGENT', [
            'provider_track_status' => 'Undelivered-EN-ROUTE',
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'last_scan_activity' => 'Undelivered-EN-ROUTE',
            'awb' => 'AWB-AGENT',
        ]);
        $payload = [
            'releases' => [
                $undelivered['row']->id => 'available',
            ],
            'confirm_release' => '1',
        ];

        $this->actingAs($agent)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $undelivered['fulfilment']), $payload)
            ->assertForbidden();
        $this->actingAs($hardware)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $undelivered['fulfilment']), $payload)
            ->assertForbidden();

        $this->actingAs($hardware)
            ->get(route('inventory.hardware-fulfilments.show', $undelivered['fulfilment']))
            ->assertOk()
            ->assertDontSee('Receive Return / Release Serial');

        $this->assertSame(InventorySerialStatus::Sold, $undelivered['serial']->fresh()->status);
        $this->assertSame(0, AuditLog::query()->where('event', HardwareReturnSerialReleaseService::AUDIT_EVENT)->count());

        $delivered = $this->fixture('RBP-DELIVERED', [
            'provider_track_status' => 'Delivered',
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'last_scan_activity' => 'Delivered',
            'awb' => 'AWB-DELIVERED',
        ]);
        $inTransit = $this->fixture('RBP-TRANSIT', [
            'provider_track_status' => 'In Transit',
            'provider_track_normalized' => ShiprocketTrackNormalized::InTransit->value,
            'last_scan_activity' => 'In Transit',
            'awb' => 'AWB-TRANSIT',
        ]);

        $this->actingAs($admin)
            ->get(route('inventory.hardware-fulfilments.show', $delivered['fulfilment']))
            ->assertOk()
            ->assertDontSee('Receive Return / Release Serial');
        $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $delivered['fulfilment']), [
                'releases' => [$delivered['row']->id => 'available'],
                'confirm_release' => '1',
            ])
            ->assertUnprocessable();
        $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.return-serials.store', $inTransit['fulfilment']), [
                'releases' => [$inTransit['row']->id => 'damaged'],
                'confirm_release' => '1',
            ])
            ->assertUnprocessable();

        $this->assertSame(InventorySerialStatus::Sold, $delivered['serial']->fresh()->status);
        $this->assertSame(InventorySerialStatus::Sold, $inTransit['serial']->fresh()->status);
    }

    public function test_refunded_and_unshipped_fulfilments_can_release_and_customer_360_shows_the_trigger(): void
    {
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $refunded = $this->fixture('RBP-REFUNDED', [
            'provider_track_status' => 'Delivered',
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'last_scan_activity' => 'Delivered',
            'awb' => 'AWB-REFUNDED',
        ], 'refunded');
        $unshipped = $this->fixture('RBP-UNSHIPPED');

        $this->actingAs($admin)
            ->get(route('inventory.hardware-fulfilments.show', $refunded['fulfilment']))
            ->assertOk()
            ->assertSee('Receive Return / Release Serial');
        $this->actingAs($admin)
            ->get(route('inventory.hardware-fulfilments.show', $unshipped['fulfilment']))
            ->assertOk()
            ->assertSee('Receive Return / Release Serial');

        $presented = app(HardwareFulfilmentCustomer360Presenter::class)->present($refunded['order'], $admin);
        $this->assertTrue($presented['canReceiveReturn'] ?? false);
        $html = view('customer-360.partials.hardware-fulfilment', [
            'hardwareFulfilment' => $presented,
        ])->render();
        $this->assertStringContainsString('Receive return', $html);
        $this->assertStringContainsString('Receive Return / Release Serial', $html);

        $agentView = app(HardwareFulfilmentCustomer360Presenter::class)->present($refunded['order'], $agent);
        $this->assertFalse($agentView['canReceiveReturn'] ?? true);
        $agentHtml = view('customer-360.partials.hardware-fulfilment', [
            'hardwareFulfilment' => $agentView,
        ])->render();
        $this->assertStringNotContainsString('Receive return', $agentHtml);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);
        InventoryUserBranch::query()->create([
            'user_id' => $user->id,
            'branch_id' => $this->branch->id,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $shipmentOverrides
     * @return array{fulfilment: HardwareFulfilment, row: HardwareFulfilmentSerial, serial: InventorySerial, invoice: StatutoryInvoice, order: Order}
     */
    private function fixture(string $sourceId, array $shipmentOverrides = [], string $paymentStatus = 'paid'): array
    {
        $actor = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $support = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'MFS110',
            'status' => 'active',
            'customer_name' => 'Buyer',
            'payment_amount' => 2549,
            'created_by' => $actor->id,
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
            'payment_status' => $paymentStatus,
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
        app(InventoryStockService::class)->stockInSerialized(
            $this->product,
            $this->branch,
            [$serialNumber],
            $actor,
        );
        $serial = InventorySerial::query()->where('serial_number', $serialNumber)->firstOrFail();
        app(InventoryStockService::class)->markSerialSold($serial, $this->branch);
        $serial->refresh();

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::Shipped,
            'support_order_id' => $support->id,
            'statutory_invoice_id' => $invoice->id,
            'fulfilment_branch_id' => $this->branch->id,
            'ingested_at' => now(),
            'shipped_at' => now(),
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

        if ($shipmentOverrides !== []) {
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
            ], $shipmentOverrides));
            $fulfilment->forceFill([
                'shipment_id' => $shipment->id,
                'awb' => $shipment->awb,
            ])->save();
        }

        return [
            'fulfilment' => $fulfilment->fresh(['serials', 'shipment', 'commerceOrder', 'statutoryInvoice']),
            'row' => $row->fresh(),
            'serial' => $serial->fresh(),
            'invoice' => $invoice->fresh(),
            'order' => $support,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceSnapshot(StatutoryInvoice $invoice): array
    {
        $snapshot = $invoice->only([
            'invoice_number',
            'status',
            'document_type',
            'invoice_value',
            'taxable_value',
            'tax_total',
            'idempotency_key',
            'issued_at',
            'updated_at',
        ]);

        foreach ($snapshot as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $snapshot[$key] = $value->format('Y-m-d H:i:s.u');
            } elseif ($value instanceof \BackedEnum) {
                $snapshot[$key] = $value->value;
            }
        }

        return $snapshot;
    }

    private function availableQty(): int
    {
        return (int) InventoryStockBalance::query()
            ->where('product_id', $this->product->id)
            ->where('branch_id', $this->branch->id)
            ->value('available_qty');
    }
}
