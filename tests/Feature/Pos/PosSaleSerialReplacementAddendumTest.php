<?php

namespace Tests\Feature\Pos;

use App\Enums\InventorySaleStatus;
use App\Enums\PosSerialSwapReturnedCondition;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventorySaleSerial;
use App\Models\PosCustomerRequestedSerialExchange;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceDocument;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Services\Pos\SerialReplacementAddendumPdfRenderer;
use App\Services\StatutoryInvoice\StatutoryDocumentService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosSaleSerialReplacementAddendumTest extends TestCase
{
    use RefreshDatabase;

    private InventoryBranch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->configureLocationSellerIdentity();

        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi retail',
            'is_active' => true,
        ]);
    }

    public function test_authorized_user_downloads_addendum_without_changing_the_statutory_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 14:30:00', 'Asia/Kolkata'));
        [$sale, $actor, $invoice] = $this->completedSale(withStatutoryInvoice: true);

        $document = app(StatutoryDocumentService::class)->generate($invoice->fresh());
        $invoiceBefore = $invoice->fresh()->getAttributes();
        $documentBefore = $document->fresh()->getAttributes();
        $pdfBefore = app(StatutoryDocumentService::class)->binary($document->fresh());

        $this->exchangeSerial($sale, $actor);
        $this->assertSame($invoiceBefore, $invoice->fresh()->getAttributes());
        $this->assertSame($pdfBefore, app(StatutoryDocumentService::class)->binary($document->fresh()));

        $exchange = PosCustomerRequestedSerialExchange::query()->where('inventory_sale_id', $sale->id)->firstOrFail();
        $active = $this->activeSerials($sale);

        $this->actingAs($actor)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('Replacement Slip (PDF)', false)
            ->assertSee(route('pos.sales.serial-exchanges.pdf', [$sale, $exchange], false), false);

        $response = $this->actingAs($actor)->get(route('pos.sales.serial-exchanges.pdf', [$sale, $exchange]));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $binary = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $binary);
        $this->assertStringContainsString('/Count 1 >>', $binary);
        $this->assertSame(1, preg_match_all('/\/Type \/Page /', $binary));

        $text = $this->pdfText($binary);
        $this->assertStringContainsString(SerialReplacementAddendumPdfRenderer::TITLE, $text);
        $this->assertStringContainsString('INV-0767321 | 26 Sep 2026', $text);
        $this->assertStringContainsString('POS-6754', $text);
        $this->assertStringContainsString('07 Dec 2026, 14:30', $text);
        $this->assertStringContainsString('Avinash', $text);
        $this->assertStringContainsString('Counter Buyer', $text);
        $this->assertStringContainsString('12 Market Road, New Delhi', $text);
        $this->assertStringContainsString('99999006754', $text);
        $this->assertStringContainsString('07AABCU9603R1ZM', $text);
        $this->assertStringContainsString('RBPB1000L1', $text);
        $this->assertStringContainsString('LN2505154833', $text);
        $this->assertStringContainsString(SerialReplacementAddendumPdfRenderer::RETURNED_MARK, $text);
        $this->assertStringContainsString('LN2505155964', $text);
        $this->assertStringContainsString(SerialReplacementAddendumPdfRenderer::REPLACEMENT_MARK, $text);
        $this->assertStringContainsString('Resaleable', $text);
        $this->assertStringContainsString('Customer brought the wrong unit back to the counter.', $text);
        foreach ($active as $index => $serial) {
            $this->assertStringContainsString(($index + 1).'. '.$serial, $text);
        }
        $this->assertStringNotContainsString('1. LN2505154833', $text);
        $this->assertStringContainsString('Equal-value 1-for-1 unit serial replacement (Rs.0 value / GST change).', $text);
        $this->assertStringContainsString('Original Tax Invoice remains unchanged for GST records.', $text);
        $this->assertStringContainsString('Returned serial is no longer associated with this order.', $text);
        $this->assertStringContainsString('GSTIN 07AAICP1128M1Z9', $text);
        $this->assertStringContainsString('CIN: U72300DL2015PTC280283', $text);
        $this->assertStringContainsString('For Phil Technologies (P) Limited', $text);
        $this->assertStringContainsString('/Logo Do', $binary);
        $this->assertStringContainsString('/Stamp Do', $binary);

        $this->assertSame($invoiceBefore, $invoice->fresh()->getAttributes());
        $this->assertSame($documentBefore, StatutoryInvoiceDocument::query()->findOrFail($document->id)->getAttributes());
        $this->assertSame($pdfBefore, app(StatutoryDocumentService::class)->binary($document->fresh()));

        $this->actingAs($actor)
            ->get(route('pos.sales.invoice', $sale))
            ->assertOk()
            ->assertSee('LN2505155964', false)
            ->assertSee('LN2505155961', false)
            ->assertSee('LN2505155965', false)
            ->assertSee('LN2505155971', false)
            ->assertSee('Serial Replacement Note: Replaced LN2505154833 → LN2505155964 on 07 Dec 2026', false);
    }

    public function test_cross_sale_exchange_is_not_found_and_unauthorized_user_is_forbidden(): void
    {
        [$sale, $actor] = $this->completedSale(withStatutoryInvoice: true);
        $this->exchangeSerial($sale, $actor);
        $exchange = PosCustomerRequestedSerialExchange::query()->where('inventory_sale_id', $sale->id)->firstOrFail();

        $other = InventorySale::query()->create([
            'sale_no' => 'POS-OTHER',
            'branch_id' => $this->branch->id,
            'status' => InventorySaleStatus::Completed,
            'created_by' => $actor->id,
            'completed_at' => now(),
        ]);

        $this->actingAs($actor)
            ->get(route('pos.sales.serial-exchanges.pdf', [$other, $exchange]))
            ->assertNotFound();

        $stranger = User::factory()->create(['is_active' => true]);
        $stranger->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($stranger)
            ->get(route('pos.sales.serial-exchanges.pdf', [$sale, $exchange]))
            ->assertForbidden();
    }

    public function test_addendum_uses_internal_receipt_when_the_sale_has_no_statutory_invoice(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 14:30:00', 'Asia/Kolkata'));
        [$sale, $actor] = $this->completedSale(withStatutoryInvoice: false);
        $this->exchangeSerial($sale, $actor);
        $exchange = PosCustomerRequestedSerialExchange::query()->where('inventory_sale_id', $sale->id)->firstOrFail();

        $response = $this->actingAs($actor)->get(route('pos.sales.serial-exchanges.pdf', [$sale, $exchange]));
        $response->assertOk();
        $text = $this->pdfText($response->getContent());
        $this->assertStringContainsString('Internal Receipt', $text);
        $this->assertStringNotContainsString('INV-0767321', $text);
        $this->assertSame(0, StatutoryInvoice::query()->count());
    }

    private function pdfText(string $pdf): string
    {
        return str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $pdf);
    }

    /**
     * @return list<string>
     */
    private function activeSerials(InventorySale $sale): array
    {
        return InventorySaleSerial::query()
            ->where('sale_id', $sale->id)
            ->orderBy('id')
            ->with('serial')
            ->get()
            ->map(fn (InventorySaleSerial $row): string => (string) $row->serial?->serial_number)
            ->all();
    }

    private function exchangeSerial(InventorySale $sale, User $actor): void
    {
        $assignment = InventorySaleSerial::query()
            ->where('sale_id', $sale->id)
            ->whereHas('serial', fn ($query) => $query->where('serial_number', 'LN2505154833'))
            ->firstOrFail();

        $this->actingAs($actor)
            ->post(route('pos.sales.swap-serials.store', $sale), [
                'inventory_sale_serial_id' => $assignment->id,
                'replacement_serial_number' => 'LN2505155964',
                'returned_unit_condition' => PosSerialSwapReturnedCondition::Resaleable->value,
                'reason' => 'Customer brought the wrong unit back to the counter.',
                'idempotency_key' => 'addendum-'.$sale->id,
            ])
            ->assertRedirect(route('pos.sales.show', $sale));
    }

    /**
     * @return array{0: InventorySale, 1: User, 2?: StatutoryInvoice}
     */
    private function completedSale(bool $withStatutoryInvoice): array
    {
        $actor = User::factory()->create([
            'is_active' => true,
            'name' => 'Avinash',
        ]);
        $actor->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $product = InventoryProduct::query()->create([
            'sku' => 'RBPB1000L1',
            'name' => 'Power bank',
            'gst_percentage' => 18,
            'unit_price' => 3894,
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $sold = ['LN2505154833', 'LN2505155961', 'LN2505155965', 'LN2505155971'];
        $replacement = 'LN2505155964';
        app(InventoryStockService::class)->stockInSerialized($product, $this->branch, [...$sold, $replacement], $actor);

        $sale = app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Counter Buyer', 'phone' => '99999006754'],
            lines: [['product_id' => $product->id, 'qty' => 4, 'serials' => $sold]],
            paymentMethod: 'Cash',
            actor: $actor,
        );
        $sale->update([
            'sale_no' => 'POS-6754',
            'buyer_name' => 'Counter Buyer',
            'buyer_gstin' => '07AABCU9603R1ZM',
            'billing_address' => '12 Market Road, New Delhi',
        ]);

        $invoice = null;
        if ($withStatutoryInvoice) {
            $invoice = StatutoryInvoice::query()->create([
                'invoice_number' => 'INV-0767321',
                'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
                'status' => StatutoryInvoiceStatus::Issued,
                'channel' => StatutoryInvoiceChannel::DeskPos,
                'inventory_sale_id' => $sale->id,
                'source_type' => StatutoryInvoiceSourceType::InventorySale,
                'source_id' => (string) $sale->id,
                'idempotency_key' => 'inv-0767321-'.$sale->id,
                'seller_gstin' => '07AAICP1128M1Z9',
                'seller_name' => 'Phil Technologies (P) Limited',
                'buyer_name' => 'Counter Buyer',
                'buyer_gstin' => '07AABCU9603R1ZM',
                'billing_address' => '12 Market Road, New Delhi',
                'place_of_supply_state' => 'Delhi',
                'taxable_value' => '13186.44',
                'tax_total' => '2373.56',
                'invoice_value' => '15560.00',
                'issued_at' => Carbon::parse('2026-09-26 10:00:00', 'Asia/Kolkata'),
            ]);
            $sale->update(['statutory_invoice_id' => $invoice->id]);
        }

        return $invoice === null
            ? [$sale->fresh(), $actor->fresh()]
            : [$sale->fresh(), $actor->fresh(), $invoice->fresh()];
    }
}
