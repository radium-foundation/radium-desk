<?php

namespace Tests\Feature\Inventory;

use App\Enums\InventoryFinanceHandoffStatus;
use App\Enums\InventorySaleStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\FinanceJournal;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventorySalePlaceOfSupplyCorrection;
use App\Models\InventoryUserBranch;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSalePlaceOfSupplyCorrectionService;
use App\Services\Inventory\PosSaleService;
use App\Services\StatutoryInvoice\GstSplitService;
use App\Services\StatutoryInvoice\StatutoryMintEligibility;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosSalePlaceOfSupplyCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $finance;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        config([
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
        ]);
        $this->configureLocationSellerIdentity();

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);

        $this->finance = User::factory()->create(['is_active' => true]);
        $this->finance->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->viewer = User::factory()->create(['is_active' => true]);
        $this->viewer->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
    }

    public function test_pos_6893_style_regression_fixture_correction_then_eligible_without_issuing(): void
    {
        $branch = $this->delhiRetailBranch();
        $product = $this->stockedProduct($branch);
        InventoryUserBranch::query()->create(['user_id' => $this->finance->id, 'branch_id' => $branch->id]);

        $sale = $this->legacyB2bSaleWithoutPlace($branch, $product, '04AAAAA0000A1Z5');
        $journalId = $sale->finance_journal_id;
        $this->assertSame(InventoryFinanceHandoffStatus::Posted, $sale->finance_handoff_status);

        $this->actingAs($this->finance)
            ->post(route('pos.sales.correct-place-of-supply', $sale), [
                'place_of_supply_state' => 'Chandigarh',
                'reason' => 'Pre-invoice correction per Finance review.',
            ])
            ->assertRedirect(route('pos.sales.show', $sale))
            ->assertSessionHas('status');

        $sale->refresh();
        $this->assertSame('Chandigarh', $sale->place_of_supply_state);
        $this->assertSame($journalId, $sale->finance_journal_id);
        $this->assertNull($sale->statutory_invoice_id);
        $this->assertSame(0, StatutoryInvoice::query()->where('inventory_sale_id', $sale->id)->count());

        $audit = InventorySalePlaceOfSupplyCorrection::query()->firstOrFail();
        $this->assertSame($sale->id, $audit->inventory_sale_id);
        $this->assertSame($this->finance->id, $audit->actor_user_id);
        $this->assertNull($audit->previous_place_of_supply_state);
        $this->assertSame('Chandigarh', $audit->new_place_of_supply_state);
        $this->assertFalse($audit->tax_classification_changed);

        $eligibility = app(StatutoryMintEligibility::class)->evaluateSale($sale);
        $this->assertTrue($eligibility->eligible);

        $this->assertSame(0, StatutoryInvoice::query()->where('inventory_sale_id', $sale->id)->count());
    }

    public function test_unauthorized_user_receives_403(): void
    {
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z5');

        $this->actingAs($this->viewer)
            ->post(route('pos.sales.correct-place-of-supply', $sale), [
                'place_of_supply_state' => 'Karnataka',
                'reason' => 'Should not apply',
            ])
            ->assertForbidden();
    }

    public function test_non_completed_sale_rejected(): void
    {
        $branch = $this->delhiRetailBranch();
        $product = $this->stockedProduct($branch);
        $sale = InventorySale::query()->create([
            'sale_no' => 'POS-TEST-1',
            'branch_id' => $branch->id,
            'status' => InventorySaleStatus::Cancelled,
            'subtotal' => 100,
            'tax' => 18,
            'total' => 118,
            'finance_handoff_status' => InventoryFinanceHandoffStatus::Skipped,
        ]);

        $this->expectException(ValidationException::class);
        app(PosSalePlaceOfSupplyCorrectionService::class)->correct($sale, $this->finance, 'Delhi', 'Reason');
    }

    public function test_existing_statutory_invoice_id_rejected(): void
    {
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z3');
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-TEST-999',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::InventorySale,
            'source_id' => (string) $sale->id,
            'idempotency_key' => 'test:inv:999',
            'buyer_name' => 'Buyer',
            'inventory_sale_id' => $sale->id,
            'taxable_value' => 100,
            'tax_total' => 18,
            'invoice_value' => 118,
            'issued_at' => now(),
        ]);
        $sale->update(['statutory_invoice_id' => $invoice->id]);

        $this->expectException(ValidationException::class);
        app(PosSalePlaceOfSupplyCorrectionService::class)->correct($sale, $this->finance, 'Delhi', 'Reason');
    }

    public function test_linked_statutory_row_rejects_even_when_sale_link_null(): void
    {
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z3');
        StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-TEST-998',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::InventorySale,
            'source_id' => (string) $sale->id,
            'idempotency_key' => 'test:inv:998',
            'buyer_name' => 'Buyer',
            'inventory_sale_id' => $sale->id,
            'taxable_value' => 100,
            'tax_total' => 18,
            'invoice_value' => 118,
            'issued_at' => now(),
        ]);

        $this->expectException(ValidationException::class);
        app(PosSalePlaceOfSupplyCorrectionService::class)->correct($sale, $this->finance, 'Delhi', 'Reason');
    }

    public function test_blank_reason_rejected(): void
    {
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z3');

        $this->actingAs($this->finance)
            ->post(route('pos.sales.correct-place-of-supply', $sale), [
                'place_of_supply_state' => 'Delhi',
                'reason' => '   ',
            ])
            ->assertSessionHasErrors('reason');
    }

    public function test_audit_failure_rolls_back_sale_update(): void
    {
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z5');
        InventorySalePlaceOfSupplyCorrection::creating(static function (): void {
            throw new \RuntimeException('Audit persistence failed.');
        });

        try {
            app(PosSalePlaceOfSupplyCorrectionService::class)->correct($sale, $this->finance, 'Chandigarh', 'Test rollback');
            $this->fail('Expected correction to fail when audit persistence fails.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertNull($sale->fresh()->place_of_supply_state);
        $this->assertSame(0, InventorySalePlaceOfSupplyCorrection::query()->count());
    }

    public function test_tax_classification_change_blocks_issuance_until_acknowledged(): void
    {
        InventoryUserBranch::query()->create([
            'user_id' => $this->finance->id,
            'branch_id' => $this->delhiRetailBranch()->id,
        ]);
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z3');
        $sale->update(['place_of_supply_state' => 'Delhi']);

        app(PosSalePlaceOfSupplyCorrectionService::class)->correct($sale, $this->finance, 'Karnataka', 'Interstate correction');

        $eligibility = app(StatutoryMintEligibility::class)->evaluateSale($sale->fresh());
        $this->assertFalse($eligibility->eligible);
        $this->assertContains(
            'Place of supply correction requires Finance tax review before statutory invoice issuance.',
            $eligibility->errors,
        );

        app(PosSalePlaceOfSupplyCorrectionService::class)->acknowledgeTaxReview($sale->fresh(), $this->finance, 'Reviewed split');
        $eligibility = app(StatutoryMintEligibility::class)->evaluateSale($sale->fresh());
        $this->assertTrue($eligibility->eligible);
    }

    public function test_interstate_gst_split_uses_igst(): void
    {
        $split = app(GstSplitService::class)->splitLine('07', 'Karnataka', 18.0, 1000.0, 180.0);
        $this->assertSame(0.0, $split->cgst);
        $this->assertSame(0.0, $split->sgst);
        $this->assertSame(180.0, $split->igst);
        $this->assertFalse($split->intraState);
    }

    public function test_intrastate_gst_split_uses_cgst_and_sgst(): void
    {
        $split = app(GstSplitService::class)->splitLine('07', 'Delhi', 18.0, 1000.0, 180.0);
        $this->assertSame(90.0, $split->cgst);
        $this->assertSame(90.0, $split->sgst);
        $this->assertSame(0.0, $split->igst);
        $this->assertTrue($split->intraState);
    }

    public function test_finance_journal_unchanged_after_correction(): void
    {
        $sale = $this->legacyB2bSaleWithoutPlace($this->delhiRetailBranch(), $this->stockedProduct(), '04AAAAA0000A1Z5');
        $before = FinanceJournal::query()->with('lines')->findOrFail($sale->finance_journal_id);

        app(PosSalePlaceOfSupplyCorrectionService::class)->correct($sale, $this->finance, 'Chandigarh', 'Correction');

        $after = FinanceJournal::query()->with('lines')->findOrFail($sale->fresh()->finance_journal_id);
        $this->assertSame((float) $before->lines->sum('debit'), (float) $after->lines->sum('debit'));
    }

    /**
     * @return InventoryBranch
     */
    private function delhiRetailBranch()
    {
        $branch = InventoryBranch::query()->firstOrCreate(
            ['code' => 'DELHI-RETAIL'],
            ['name' => 'Delhi Retail', 'is_active' => true],
        );
        InventoryUserBranch::query()->firstOrCreate([
            'user_id' => $this->seller->id,
            'branch_id' => $branch->id,
        ]);

        return $branch;
    }

    private function stockedProduct($branch = null)
    {
        $branch ??= $this->delhiRetailBranch();
        $product = InventoryProduct::query()->firstOrCreate(
            ['sku' => 'P30-39-SNAP'],
            [
                'name' => 'P30-39 snapshot product',
                'hsn_code' => '84716050',
                'uqc' => 'NOS',
                'gst_percentage' => 18,
                'unit_price' => 100,
                'is_serialized' => false,
                'is_active' => true,
            ],
        );
        app(InventoryStockService::class)->stockInQuantity($product, $branch, 50, $this->seller);

        return $product;
    }

    private function legacyB2bSaleWithoutPlace($branch, $product, string $buyerGstin): InventorySale
    {
        $billingState = match (substr($buyerGstin, 0, 2)) {
            '07' => 'Delhi',
            '04' => 'Chandigarh',
            default => 'Delhi',
        };
        $billingCity = $billingState === 'Chandigarh' ? 'Chandigarh' : 'New Delhi';
        $billingPin = $billingState === 'Chandigarh' ? '160020' : '110001';

        $sale = app(PosSaleService::class)->completeSale(
            branch: $branch,
            customer: ['name' => 'B2B Buyer', 'phone' => '900000039'.random_int(0, 9)],
            lines: [['product_id' => $product->id, 'qty' => 1]],
            paymentMethod: 'Cash',
            actor: $this->seller,
            idempotencyKey: 'legacy-b2b-'.uniqid(),
            statutory: [
                'buyer_gstin' => $buyerGstin,
                'billing_address' => 'Fixture billing line',
                'billing_city' => $billingCity,
                'billing_state' => $billingState,
                'billing_pincode' => $billingPin,
                'place_of_supply_state' => $billingState,
            ],
        );

        if ($sale->statutory_invoice_id !== null) {
            StatutoryInvoice::query()->whereKey($sale->statutory_invoice_id)->delete();
            $sale->forceFill(['statutory_invoice_id' => null])->saveQuietly();
        }
        StatutoryInvoice::query()->where('inventory_sale_id', $sale->id)->delete();
        $sale->forceFill(['place_of_supply_state' => null])->saveQuietly();

        return $sale->fresh();
    }
}
