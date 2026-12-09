<?php

namespace Tests\Feature\Pos;

use App\Enums\InventorySaleStatus;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventoryUserBranch;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Services\ServicePos\ServicePaymentService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosSalesListInvoiceDateAndPaymentStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private InventoryBranch $branch;

    private ServicePaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
        config([
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
        ]);

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
        InventoryUserBranch::query()->create([
            'user_id' => $this->seller->id,
            'branch_id' => $this->branch->id,
        ]);
        $this->payments = app(ServicePaymentService::class);
    }

    public function test_sales_list_shows_ist_invoice_date_between_sale_and_invoice(): void
    {
        $sale = $this->completeSale('pos-date-1', '9000002101', 'Date Buyer', 'UPI', 'UTR-DATE-1');
        $invoice = $sale->statutoryInvoice;
        $this->assertNotNull($invoice);

        DB::table('statutory_invoices')->where('id', $invoice->id)->update([
            'issued_at' => '2026-12-08 20:30:00',
        ]);

        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);

        try {
            $response = $this->actingAs($this->seller)->get(route('pos.sales.index'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $response->assertOk();
        $response->assertSeeInOrder([
            'Green = Paid · Orange = Partial · Red = Unpaid',
            '>Sale</th>',
            'Invoice Date',
            '>Invoice</th>',
            '>Status</th>',
        ], false);
        $response->assertDontSee('>Payment</th>', false);
        $response->assertDontSee('P = Paid · PP = Partial Paid · U = Unpaid', false);
        $response->assertSeeInOrder([
            $sale->sale_no,
            '09 Dec 2026',
            $invoice->invoice_number,
        ], false);
        $response->assertDontSee('08 Dec 2026', false);
    }

    public function test_sales_list_payment_badges_follow_finance_allocations_not_pos_tender(): void
    {
        $paid = $this->completeSale('pos-pay-paid', '9000002201', 'Paid Buyer', 'Cash', 'TENDER-PAID');
        $partial = $this->completeSale('pos-pay-partial', '9000002202', 'Partial Buyer', 'UPI', 'TENDER-PARTIAL');
        $unpaid = $this->completeSale('pos-pay-unpaid', '9000002203', 'Unpaid Buyer', 'Cash', 'TENDER-UNPAID-ONLY');
        $cancelled = $this->completeSale('pos-pay-cancelled', '9000002204', 'Cancelled Buyer', 'Cash', 'TENDER-CANCELLED');
        $returned = $this->completeSale('pos-pay-returned', '9000002205', 'Returned Buyer', 'Cash', 'TENDER-RETURNED');
        $cancelledInvoice = $this->completeSale('pos-pay-inv-cancelled', '9000002206', 'Invoice Cancelled Buyer', 'Cash', 'TENDER-INV-CANCEL');
        $uninvoiced = $this->saleWithoutInvoice();

        $paidTotal = round((float) $paid->statutoryInvoice->invoice_value, 2);
        $partialTotal = round((float) $partial->statutoryInvoice->invoice_value, 2);
        $unpaidTotal = round((float) $unpaid->statutoryInvoice->invoice_value, 2);

        $this->allocate($paid, round($paidTotal / 2, 2), 'FIN-PAID-1');
        $this->allocate($paid, round($paidTotal - round($paidTotal / 2, 2), 2), 'FIN-PAID-2');
        $this->allocate($partial, 40.00, 'FIN-PARTIAL-1');

        $this->assertSame('Cash', $unpaid->payment_method);
        $this->assertSame('TENDER-UNPAID-ONLY', $unpaid->payment_reference);
        $this->assertSame('Cash', $unpaid->statutoryInvoice->payment_method);
        $this->assertSame(0, PaymentAllocation::query()->where('statutory_invoice_id', $unpaid->statutoryInvoice->id)->count());

        app(PosSaleService::class)->cancelSale($cancelled, $this->seller, 'Customer declined');
        app(PosSaleService::class)->returnSale($returned, $this->seller, 'Customer returned the unit');
        $cancelledInvoice->statutoryInvoice->update([
            'status' => StatutoryInvoiceStatus::Cancelled,
            'cancelled_at' => now(),
            'cancel_reason' => 'Issued in error',
            'cancelled_by' => $this->seller->id,
        ]);

        $response = $this->actingAs($this->seller)->get(route('pos.sales.index'));
        $response->assertOk();
        $html = $response->getContent();

        $paidTip = 'Paid (₹'.number_format($paidTotal, 2, '.', ',').' / ₹'.number_format($paidTotal, 2, '.', ',').')';
        $partialTip = 'Partial Paid (₹40.00 / ₹'.number_format($partialTotal, 2, '.', ',').')';
        $unpaidTip = 'Unpaid (₹0.00 / ₹'.number_format($unpaidTotal, 2, '.', ',').')';

        $this->assertStringContainsString('class="pos-sale-pay-dot pos-sale-pay-dot--paid" title="'.$paidTip.'" aria-label="'.$paidTip.'"', $html);
        $this->assertStringContainsString('class="text-primary">'.$paid->sale_no.'</a>', $html);
        $this->assertStringContainsString('.pos-sale-pay-dot--paid { background: #16a34a; }', $html);
        $this->assertStringContainsString('.pos-sale-pay-dot {', $html);
        $this->assertStringContainsString('width: 9px;', $html);
        $this->assertStringContainsString('height: 9px;', $html);

        $this->assertStringContainsString('class="pos-sale-pay-dot pos-sale-pay-dot--partial" title="'.$partialTip.'" aria-label="'.$partialTip.'"', $html);
        $this->assertStringContainsString('.pos-sale-pay-dot--partial { background: #d97706; }', $html);

        $this->assertStringContainsString('class="pos-sale-pay-dot pos-sale-pay-dot--unpaid" title="'.$unpaidTip.'" aria-label="'.$unpaidTip.'"', $html);
        $this->assertStringContainsString('.pos-sale-pay-dot--unpaid { background: #dc2626; }', $html);

        $this->assertSame(1, substr_count($html, 'title="Paid ('));
        $this->assertSame(1, substr_count($html, 'title="Partial Paid ('));
        $this->assertSame(1, substr_count($html, 'title="Unpaid ('));
        $this->assertSame(4, substr_count($html, 'pos-sale-pay-dot pos-sale-pay-dot--none'));
        $this->assertStringNotContainsString('pos-sale-pay__code', $html);
        $this->assertStringNotContainsString('>Payment</th>', $html);
        $this->assertStringNotContainsString('finance/customer-ledger', $html);
        $this->assertDoesNotMatchRegularExpression('/<a[^>]*style="[^"]*color:/', $html);
        $this->assertStringContainsString($cancelled->sale_no, $html);
        $this->assertStringContainsString($returned->sale_no, $html);
        $this->assertStringContainsString($cancelledInvoice->sale_no, $html);
        $this->assertStringContainsString($uninvoiced->sale_no, $html);
        $this->assertStringContainsString('Cancelled', $html);
        $this->assertStringContainsString('Returned', $html);
    }

    public function test_sales_list_payment_allocation_query_does_not_grow_per_sale(): void
    {
        $this->completeSale('pos-pay-q1', '9000002301', 'Query One', 'Cash');
        $this->completeSale('pos-pay-q2', '9000002302', 'Query Two', 'UPI', 'UTR-Q2');

        $first = $this->allocationQueriesForIndex();
        $this->assertCount(1, $first);
        $this->assertStringContainsString('sum(', strtolower($first[0]['query']));
        $this->assertStringContainsString('group by', strtolower($first[0]['query']));

        $this->completeSale('pos-pay-q3', '9000002303', 'Query Three', 'Cash');
        $this->completeSale('pos-pay-q4', '9000002304', 'Query Four', 'Cash');
        $this->completeSale('pos-pay-q5', '9000002305', 'Query Five', 'Card', 'CARD-Q5');
        $this->completeSale('pos-pay-q6', '9000002306', 'Query Six', 'Cash');

        $second = $this->allocationQueriesForIndex();
        $this->assertCount(1, $second);
        $this->assertStringContainsString('group by', strtolower($second[0]['query']));
        $this->assertCount(6, $second[0]['bindings']);
    }

    public function test_sales_list_empty_state_spans_invoice_date_and_payment_columns(): void
    {
        $this->actingAs($this->seller)
            ->get(route('pos.sales.index', ['q' => 'no-such-pos-sale']))
            ->assertOk()
            ->assertSee('colspan="7"', false)
            ->assertDontSee('colspan="8"', false)
            ->assertDontSee('colspan="6"', false);
    }

    public function test_sales_list_links_customer_to_ledger_when_finance_can_view(): void
    {
        $sale = $this->completeSale('pos-ledger-link', '9000002401', 'Ledger Buyer', 'Cash', 'TENDER-LEDGER-LINK');
        $this->assertNotNull($sale->customer_id);

        $ledgerUrl = route('finance.customer-ledger.index', ['customer_id' => $sale->customer_id]);

        $this->actingAs($this->seller)
            ->get(route('pos.sales.index'))
            ->assertOk()
            ->assertDontSee($ledgerUrl, false)
            ->assertDontSee('>Ledger</a>', false);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)
            ->get(route('pos.sales.index'))
            ->assertOk()
            ->assertSee($ledgerUrl, false)
            ->assertSee('>Ledger</a>', false)
            ->assertSee('class="text-primary">'.$sale->sale_no.'</a>', false);
    }

    /**
     * @return list<array{query: string, bindings: array<int, mixed>}>
     */
    private function allocationQueriesForIndex(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($this->seller)
            ->get(route('pos.sales.index'))
            ->assertOk();

        return collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'payment_allocations'))
            ->values()
            ->all();
    }

    private function allocate(InventorySale $sale, float $amount, string $reference): void
    {
        $invoice = $sale->statutoryInvoice;
        $customer = $sale->customer;
        $this->assertNotNull($invoice);
        $this->assertNotNull($customer);

        $payment = $this->payments->recordPayment(
            customer: $customer,
            amount: $amount,
            method: 'Cash',
            paymentDate: now(),
            actor: $this->seller,
            reference: $reference,
        );

        $this->payments->allocatePayment(
            payment: $payment,
            invoice: $invoice,
            amount: $amount,
            actor: $this->seller,
        );
    }

    private function saleWithoutInvoice(): InventorySale
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'POS-LIST-NO-INV-BADGE',
            'name' => 'No statutory invoice product',
            'hsn_code' => '84716050',
            'uqc' => 'NOS',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => false,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInQuantity($product, $this->branch, 2, $this->seller);

        return InventorySale::query()->create([
            'sale_no' => 'POS-NO-STAT-BADGE',
            'invoice_number' => 'INV-DELHI-RETAIL-2026-00998',
            'branch_id' => $this->branch->id,
            'status' => InventorySaleStatus::Completed,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 18,
            'total' => 118,
            'payment_method' => 'Cash',
            'payment_reference' => 'TENDER-NO-INVOICE',
            'created_by' => $this->seller->id,
            'completed_at' => now(),
        ]);
    }

    private function completeSale(
        string $idempotencyKey,
        string $phone,
        string $name,
        string $paymentMethod,
        ?string $paymentReference = null,
    ): InventorySale {
        $product = InventoryProduct::query()->create([
            'sku' => 'POS-LIST-'.$idempotencyKey,
            'name' => 'POS list invoice product',
            'hsn_code' => '84716050',
            'uqc' => 'NOS',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => false,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInQuantity($product, $this->branch, 5, $this->seller);

        $sale = app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: [
                'name' => $name,
                'phone' => $phone,
            ],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
            ]],
            paymentMethod: $paymentMethod,
            actor: $this->seller,
            paymentReference: $paymentReference,
            idempotencyKey: $idempotencyKey,
        );

        return $sale->fresh(['statutoryInvoice', 'customer', 'branch']);
    }
}
