<?php

namespace Tests\Feature;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\AuditLog;
use App\Models\ChannelSkuMap;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\ChannelIngest\ChannelIngestAuthenticator;
use App\Services\HardwareFulfilment\HardwareFulfilmentInvoiceService;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use App\Services\IncidentReferenceService;
use App\Services\StatutoryInvoice\BuyerGstin;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerCorrectionHardwareBuyerGstinTest extends TestCase
{
    use RefreshDatabase;

    private const BOX_SECRET = 'test-radiumbox-secret';

    private const VALID_GSTIN = '06ABZPS3297F2ZU';

    private const BAD_CHECK_GSTIN = '06ABZPS3297F2Z9';

    private HardwareFulfilmentWorkflowService $workflow;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureLocationSellerIdentity();
        config([
            'channel_ingest.secrets.rdservice_in' => 'test-rdservice-in-secret',
            'channel_ingest.secrets.radiumbox_com' => self::BOX_SECRET,
            'channel_ingest.auto_issue_invoice' => false,
            'hardware_fulfilment.correlate_cashfree' => false,
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'statutory_invoices.buyer_gstin_verification.enabled' => false,
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin']);

        $product = InventoryProduct::query()->create([
            'sku' => 'RBIMSOE3L1',
            'name' => 'MSO1300',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 3049,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        ChannelSkuMap::query()->firstOrCreate(
            [
                'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
                'model_id' => 951,
            ],
            [
                'inventory_product_id' => $product->id,
                'catalog_sku' => 'MSO1300',
                'channel_sku' => 'RBIMSOE3L1',
                'notes' => 'Test-only hardware GSTIN correction map.',
            ],
        );

        $this->workflow = app(HardwareFulfilmentWorkflowService::class);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
    }

    public function test_checksum_helper_accepts_official_sample_and_keeps_format_check_backward_compatible(): void
    {
        $this->assertTrue(BuyerGstin::hasValidChecksum(self::VALID_GSTIN));
        $this->assertTrue(BuyerGstin::isValidStrict(self::VALID_GSTIN));
        $this->assertTrue(BuyerGstin::isValidStrict('06 abzps3297f2zu'));

        $this->assertFalse(BuyerGstin::hasValidChecksum(self::BAD_CHECK_GSTIN));
        $this->assertFalse(BuyerGstin::isValidStrict(self::BAD_CHECK_GSTIN));
        $this->assertTrue(BuyerGstin::isValid(self::BAD_CHECK_GSTIN));

        $this->assertFalse(BuyerGstin::hasValidChecksum('06ABZ'));
        $this->assertFalse(BuyerGstin::isValid('06ABZ'));
        $this->assertFalse(BuyerGstin::isValidStrict('06ABZ'));
        $this->assertFalse(BuyerGstin::hasValidChecksum(null));
        $this->assertFalse(BuyerGstin::isValidStrict(null));
    }

    public function test_patch_replaces_invalid_buyer_gstin_and_invoice_can_be_issued(): void
    {
        [$fulfilment, $order, $incident] = $this->issuableHardwareCase('RDE901901', '27-NOT-A-GSTIN');

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => 'Corrected Hardware Buyer',
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'buyer_gstin' => self::VALID_GSTIN,
                'reason' => 'Customer shared a corrected GSTIN before invoicing.',
                'workspace_context' => 'dashboard',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $commerce = $fulfilment->commerceOrder->fresh();
        $this->assertSame(self::VALID_GSTIN, $commerce->buyer_gstin);
        $this->assertSame('Corrected Hardware Buyer', $commerce->customer_name);
        $this->assertSame('Corrected Hardware Buyer', $order->fresh()->customer_name);

        $this->assertDatabaseHas('customer_data_corrections', [
            'order_id' => $order->id,
            'corrected_by' => $this->admin->id,
            'status' => 'applied',
        ]);
        $this->assertDatabaseHas('customer_data_correction_items', [
            'field_name' => 'buyer_gstin',
            'old_value' => '27-NOT-A-GSTIN',
            'new_value' => self::VALID_GSTIN,
        ]);

        $audit = AuditLog::query()
            ->where('event', 'customer.details.corrected')
            ->where('auditable_id', $order->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('27-NOT-A-GSTIN', $audit->old_values['buyer_gstin']);
        $this->assertSame(self::VALID_GSTIN, $audit->new_values['buyer_gstin']);

        $invoice = app(HardwareFulfilmentInvoiceService::class)->issueInvoice($fulfilment->fresh(), $this->admin);

        $this->assertSame(self::VALID_GSTIN, $invoice->buyer_gstin);
        $this->assertNotNull($invoice->invoice_number);
    }

    public function test_clearing_buyer_gstin_allows_b2c_invoice(): void
    {
        [$fulfilment, $order, $incident] = $this->issuableHardwareCase('RDE901902', '27-NOT-A-GSTIN');

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'buyer_gstin' => '27-NOT-A-GSTIN',
                'clear_buyer_gstin' => 1,
                'reason' => 'GSTIN was invalid, so this order is B2C.',
                'workspace_context' => 'dashboard',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNull($fulfilment->commerceOrder->fresh()->buyer_gstin);
        $this->assertDatabaseHas('customer_data_correction_items', [
            'field_name' => 'buyer_gstin',
            'old_value' => '27-NOT-A-GSTIN',
            'new_value' => null,
        ]);

        $audit = AuditLog::query()
            ->where('event', 'customer.details.corrected')
            ->where('auditable_id', $order->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertNull($audit->new_values['buyer_gstin']);

        $invoice = app(HardwareFulfilmentInvoiceService::class)->issueInvoice($fulfilment->fresh(), $this->admin);

        $this->assertNull($invoice->buyer_gstin);
        $this->assertNotNull($invoice->invoice_number);
    }

    public function test_invalid_checksum_is_rejected(): void
    {
        [$order, $incident, $commerce] = $this->linkedCommerceCase('RD-GSTIN-BAD', '27-NOT-A-GSTIN');

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'buyer_gstin' => self::BAD_CHECK_GSTIN,
                'reason' => 'Trying a GSTIN with a bad check digit.',
                'workspace_context' => 'dashboard',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.buyer_gstin.0', 'Enter a valid 15-character GSTIN with a valid check digit, or clear GSTIN to treat as B2C.');

        $this->assertSame('27-NOT-A-GSTIN', $commerce->fresh()->buyer_gstin);
        $this->assertDatabaseCount('customer_data_corrections', 0);
    }

    public function test_buyer_gstin_cannot_change_after_statutory_invoice(): void
    {
        [$order, $incident, $commerce] = $this->linkedCommerceCase('RD-GSTIN-ISSUED', self::VALID_GSTIN);
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-GSTIN-LOCK',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => $commerce->channel,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $commerce->source_id,
            'idempotency_key' => 'test-invoice:RD-GSTIN-ISSUED',
            'buyer_name' => $order->customer_name,
            'buyer_gstin' => self::VALID_GSTIN,
            'taxable_value' => 0,
            'discount' => 0,
            'tax_total' => 0,
            'rounding' => 0,
            'invoice_value' => 0,
            'issued_at' => now(),
        ]);
        $commerce->forceFill(['statutory_invoice_id' => $invoice->id])->save();

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'buyer_gstin' => '27AAPFU0939F1ZV',
                'reason' => 'Trying to change GSTIN after the invoice.',
                'workspace_context' => 'dashboard',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.buyer_gstin.0', 'Buyer GSTIN cannot be changed after a statutory invoice has been issued.');

        $this->assertSame(self::VALID_GSTIN, $commerce->fresh()->buyer_gstin);
        $this->assertDatabaseCount('customer_data_corrections', 0);
    }

    public function test_buyer_gstin_requires_a_linked_commerce_order(): void
    {
        $incident = $this->supportIncident('RD-NO-COMMERCE', 'RD Buyer', '9000001111');

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => 'RD Buyer',
                'customer_phone' => '9000001111',
                'buyer_gstin' => self::VALID_GSTIN,
                'reason' => 'There is no commerce order to store this GSTIN.',
                'workspace_context' => 'dashboard',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.buyer_gstin.0', 'No commerce order linked to update GSTIN.');
    }

    public function test_rd_service_correction_without_buyer_gstin_does_not_wipe_it(): void
    {
        [$order, $incident, $commerce] = $this->linkedRdCase(self::VALID_GSTIN);

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => 'Updated RD Buyer',
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'reason' => 'Spelling correction only.',
                'workspace_context' => 'customer',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $freshCommerce = $commerce->fresh();
        $this->assertSame(self::VALID_GSTIN, $freshCommerce->buyer_gstin);
        $this->assertSame('Updated RD Buyer', $order->fresh()->customer_name);
        $this->assertSame('Updated RD Buyer', $freshCommerce->customer_name);
        $this->assertDatabaseMissing('customer_data_correction_items', [
            'field_name' => 'buyer_gstin',
        ]);
    }

    public function test_issue_invoice_dialog_blocks_invalid_gstin_until_it_is_corrected(): void
    {
        [$fulfilment, $order, $incident] = $this->issuableHardwareCase('RDE901903', '27-NOT-A-GSTIN');

        $dialog = $this->actingAs($this->admin)
            ->get(route('inventory.hardware-fulfilments.action-dialog', $fulfilment))
            ->assertOk();

        $dialog->assertSee('27-NOT-A-GSTIN', false);
        $dialog->assertSee('Invalid GSTIN', false);
        $dialog->assertSee('Correct Customer GSTIN', false);
        $dialog->assertSee('data-hardware-open-workspace-modal', false);
        $dialog->assertSee('focus=gstin', false);
        $dialog->assertSee('B2B issuance requires a valid 15-character GSTIN', false);
        $this->assertMatchesRegularExpression(
            '/<button[^>]*data-hardware-action-submit[^>]*disabled/',
            $dialog->getContent(),
        );

        $form = $this->actingAs($this->admin)
            ->get(route('incidents.components.show', [
                'incident' => $incident,
                'component' => 'correct-customer-details',
                'context' => 'dashboard',
                'focus' => 'gstin',
            ]))
            ->assertOk();
        $form->assertSee('Customer GSTIN (B2B)', false);
        $form->assertSee('data-buyer-gstin-input', false);
        $form->assertSee('data-focus="gstin"', false);
        $form->assertSee('Clear GSTIN (Treat as B2C)', false);
        $form->assertSee('Current GSTIN is invalid — fix or clear to B2C before invoicing', false);
        $form->assertSee('MSO1300', false);
        $form->assertSee('SN-RDE901903-1', false);
        $form->assertDontSee('No Serial Assigned', false);

        $this->actingAs($this->admin)
            ->patchJson(route('incidents.workspace.correct-customer-details', $incident), [
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'buyer_gstin' => self::VALID_GSTIN,
                'reason' => 'Corrected before issuing the hardware invoice.',
                'workspace_context' => 'dashboard',
            ])
            ->assertOk();

        $corrected = $this->actingAs($this->admin)
            ->get(route('inventory.hardware-fulfilments.action-dialog', $fulfilment->fresh()))
            ->assertOk();
        $corrected->assertSee(self::VALID_GSTIN, false);
        $corrected->assertSee('>B2B<', false);
        $corrected->assertDontSee('Invalid GSTIN', false);
        $corrected->assertDontSee('Correct Customer GSTIN', false);
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*data-hardware-action-submit[^>]*disabled/',
            $corrected->getContent(),
        );
    }

    /**
     * @return array{0: HardwareFulfilment, 1: Order, 2: Incident}
     */
    private function issuableHardwareCase(string $sourceId, string $buyerGstin): array
    {
        $fulfilment = $this->ingestHardware($sourceId);
        $this->assignBranch($fulfilment, 'DELHI-RETAIL');
        $this->workflow->transition($fulfilment, HardwareFulfilmentState::ReadyForFulfilment);
        $this->workflow->transition($fulfilment->fresh(), HardwareFulfilmentState::SerialsAllocated);

        $fulfilment = $fulfilment->fresh(['commerceOrder.items']);
        $item = $fulfilment->commerceOrder?->items->first();
        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'commerce_order_item_id' => $item?->id,
            'line_no' => 1,
            'position' => 1,
            'serial_number' => 'SN-'.$sourceId.'-1',
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $commerce = $fulfilment->commerceOrder;
        $order = Order::query()->create([
            'order_id' => $sourceId,
            'customer_name' => $commerce?->customer_name ?: 'Hardware Buyer',
            'customer_phone' => $commerce?->customer_phone ?: '9000000099',
            'customer_email' => $commerce?->customer_email,
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $commerce?->forceFill([
            'support_order_id' => $order->id,
            'buyer_gstin' => $buyerGstin,
        ])->save();
        $fulfilment->forceFill(['support_order_id' => $order->id])->save();

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware GSTIN correction',
            'description' => 'Correct the buyer GSTIN before invoicing.',
            'status' => IncidentStatus::Open,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
            'assigned_to_user_id' => $this->admin->id,
        ]);

        return [$fulfilment->fresh(['commerceOrder']), $order, $incident];
    }

    /**
     * @return array{0: Order, 1: Incident, 2: CommerceOrder}
     */
    private function linkedCommerceCase(string $orderId, ?string $buyerGstin = null): array
    {
        $incident = $this->supportIncident($orderId, 'Commerce Buyer', '9000002222');
        $order = $incident->order;
        $commerce = CommerceOrder::query()->create([
            'order_no' => substr('CO-'.$orderId, 0, 32),
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'test:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'buyer_gstin' => $buyerGstin,
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        return [$order, $incident, $commerce];
    }

    /**
     * @return array{0: Order, 1: Incident, 2: CommerceOrder}
     */
    private function linkedRdCase(?string $buyerGstin): array
    {
        $incident = $this->supportIncident('RD-SERVICE-GSTIN', 'RD Buyer', '9123456782');
        $order = $incident->order;
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-RD-SERVICE-GSTIN',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => 'commerce_order',
            'source_id' => $order->order_id,
            'idempotency_key' => 'test:rd-service-gstin',
            'payload_hash' => hash('sha256', 'rd-service-gstin'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => false,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'buyer_gstin' => $buyerGstin,
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        return [$order, $incident, $commerce];
    }

    private function supportIncident(string $orderId, string $name, string $phone): Incident
    {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Customer correction',
            'description' => 'Customer correction.',
            'status' => IncidentStatus::Open,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
            'assigned_to_user_id' => $this->admin->id,
        ]);
    }

    private function assignBranch(HardwareFulfilment $fulfilment, string $code): void
    {
        $branch = InventoryBranch::query()->firstOrCreate(
            ['code' => $code],
            ['name' => $code, 'is_active' => true],
        );
        $fulfilment->forceFill(['fulfilment_branch_id' => $branch->id])->save();
    }

    private function ingestHardware(string $sourceId): HardwareFulfilment
    {
        $payload = [
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom->value,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'source_order_id' => $sourceId,
            'payment_status' => 'paid',
            'payment_provider' => 'cashfree',
            'payment_reference' => 'pay_'.$sourceId,
            'currency' => 'INR',
            'customer' => [
                'name' => 'Hardware Buyer',
                'phone' => '9000000099',
            ],
            'seller_gstin' => '07AAICP1128M1Z9',
            'place_of_supply_state' => 'Madhya Pradesh',
            'lines' => [[
                'description' => 'MSO1300',
                'sku' => '951',
                'qty' => 1,
                'unit_price' => 3049,
                'hsn_sac' => '84716050',
                'gst_percentage' => 18,
                'taxable_value' => 2583.90,
                'tax_total' => 465.10,
                'line_total' => 3049,
                'shipping_line_kind' => 'physical_merchandise',
                'requires_shipping' => true,
                'model_id' => 951,
            ]],
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $this->call('POST', '/api/v1/channel-orders', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DESK_CHANNEL' => StatutoryInvoiceChannel::RadiumBoxCom->value,
            'HTTP_X_DESK_TIMESTAMP' => $timestamp,
            'HTTP_X_DESK_SIGNATURE' => (new ChannelIngestAuthenticator)->signature($timestamp, $body, self::BOX_SECRET),
        ], $body)->assertCreated();

        return HardwareFulfilment::query()->where('source_id', $sourceId)->firstOrFail();
    }
}
