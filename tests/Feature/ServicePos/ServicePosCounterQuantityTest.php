<?php

namespace Tests\Feature\ServicePos;

use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\ServiceItem;
use App\Models\ServiceOrder;
use App\Models\ServiceQuote;
use App\Models\ServiceQuoteLine;
use App\Models\User;
use App\Services\ServicePos\ServicePaymentService;
use App\Services\ServicePos\ServiceQuoteService;
use App\Services\StatutoryInvoice\Data\StatutoryInvoicePdfPayload;
use App\Services\StatutoryInvoice\StatutoryDocumentService;
use App\Services\StatutoryInvoice\StatutoryInvoiceService;
use App\Support\ServicePos\ServiceQuoteLineAmounts;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\ServiceCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ServicePosCounterQuantityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $agent;

    private InventoryBranch $branch;

    private InventoryCustomer $customer;

    private ServiceItem $rdItem;

    private ServiceItem $amcItem;

    private ServiceQuoteService $quotes;

    private StatutoryInvoiceService $invoices;

    private ServicePaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Carbon::setTestNow('2026-09-17 14:00:00');

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->seed(ServiceCatalogSeeder::class);
        $this->configureLocationSellerIdentity();

        config([
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.einvoice.provider' => 'none',
        ]);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->agent = User::factory()->create(['is_active' => true]);
        $this->agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'gstin' => '07AAICP1128M1Z9',
            'is_active' => true,
        ]);
        $this->customer = InventoryCustomer::query()->create([
            'name' => 'Quantity Customer',
            'phone' => '9999900141',
            'email' => 'qty@example.test',
        ]);
        $this->rdItem = ServiceItem::query()->where('code', 'DEV-RD-1Y')->firstOrFail();
        $this->amcItem = ServiceItem::query()->where('code', 'DEV-AMC-1Y')->firstOrFail();
        $this->quotes = app(ServiceQuoteService::class);
        $this->invoices = app(StatutoryInvoiceService::class);
        $this->payments = app(ServicePaymentService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_counter_renders_editable_quantity_and_keeps_price_editable(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('service-pos.counter.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(
            'type="number" name="lines[${i}][qty]" min="1" max="9999" step="1" required class="form-control form-control-sm text-end svc-qty"',
            $html,
        );
        $this->assertStringContainsString('class="form-control form-control-sm text-end svc-price"', $html);
        $this->assertStringContainsString('qty: 1, unit_price_ex_gst: item.price_ex_gst', $html);
        $this->assertStringContainsString('qty: 1, unit_price_ex_gst: price', $html);
        $this->assertSame(1, substr_count($html, "cartBody.addEventListener('input'"));
        $this->assertSame(1, substr_count($html, "addEventListener('submit'"));
        $this->assertDoesNotMatchRegularExpression('/svc-qty"[^>]*readonly/', $html);
    }

    public function test_counter_javascript_matches_server_rounding_and_rejects_invalid_quantities(): void
    {
        $blade = file_get_contents(resource_path('views/service-pos/counter/create.blade.php'));
        $this->assertIsString($blade);
        $start = strpos($blade, '// service-pos-line-pricing:start');
        $end = strpos($blade, '// service-pos-line-pricing:end');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $functions = substr($blade, $start, $end - $start);

        $cases = [
            ['qty' => 1, 'unit' => 422.88, 'discount' => 0, 'gst' => 18],
            ['qty' => 3, 'unit' => 1000, 'discount' => 0, 'gst' => 18],
            ['qty' => 2, 'unit' => 1000, 'discount' => 100, 'gst' => 18],
            ['qty' => 1, 'unit' => 8474576271.18, 'discount' => 0, 'gst' => 18],
        ];
        $expected = array_map(function (array $case): array {
            $priced = ServiceQuoteLineAmounts::price($case['qty'], $case['unit'], $case['discount'], $case['gst']);

            return [
                'lineSubtotal' => $priced['line_subtotal'],
                'taxable' => $priced['taxable'],
                'tax' => $priced['tax_total'],
                'total' => $priced['line_total'],
            ];
        }, $cases);

        $script = $functions."\nconst cases = ".json_encode($cases).<<<'JS'
;
const priced = cases.map((line) => priceServiceLine({
    qty: line.qty,
    unit_price_ex_gst: line.unit,
    discount: line.discount,
    gst_rate: line.gst,
}));
const first = priceServiceLine({ qty: 3, unit_price_ex_gst: 1000, discount: 0, gst_rate: 18 });
const second = priceServiceLine({ qty: 2, unit_price_ex_gst: 1000, discount: 100, gst_rate: 18 });
const footer = {
    subtotal: roundMoney(first.lineSubtotal + second.lineSubtotal),
    tax: roundMoney(first.tax + second.tax),
    total: roundMoney(first.total + second.total),
};
const parsed = ['1', '9999', '', '0', '1.5', '-1', '10000', '1e2', '10.0'].map((raw) => parseQty(raw));
console.log(JSON.stringify({ priced, footer, parsed }));
JS;
        $process = new Process(['node', '-e', $script]);
        $process->mustRun();
        $actual = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        foreach ($expected as $index => $line) {
            $this->assertEquals($line['lineSubtotal'], $actual['priced'][$index]['lineSubtotal']);
            $this->assertEquals($line['taxable'], $actual['priced'][$index]['taxable']);
            $this->assertEquals($line['tax'], $actual['priced'][$index]['tax']);
            $this->assertEquals($line['total'], $actual['priced'][$index]['total']);
        }
        $this->assertEquals(5000, $actual['footer']['subtotal']);
        $this->assertEquals(882, $actual['footer']['tax']);
        $this->assertEquals(5782, $actual['footer']['total']);
        $this->assertSame([1, 9999, null, null, null, null, null, null, null], $actual['parsed']);
    }

    public function test_hardware_pos_counter_does_not_use_service_quantity_control(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('pos.counter.create'))
            ->assertOk()
            ->assertSee('Retail counter')
            ->getContent();

        $this->assertStringContainsString('pos-qty', $html);
        $this->assertStringNotContainsString('svc-qty', $html);
    }

    public function test_quantity_one_catalog_totals_remain_unchanged(): void
    {
        $quote = $this->quotes->createQuote(
            $this->customer,
            $this->branch,
            [['service_item_id' => $this->rdItem->id, 'qty' => 1]],
            $this->admin,
            billingState: 'Delhi',
            placeOfSupplyState: 'Delhi',
        );

        $line = $quote->lines->first();
        $this->assertSame(1, $line->qty);
        $this->assertSame('422.88', $line->unit_price_ex_gst);
        $this->assertSame('422.88', $line->taxable_value);
        $this->assertSame('76.12', $line->tax_total);
        $this->assertSame('499.00', $line->line_total);
        $this->assertSame('422.88', $quote->subtotal);
        $this->assertSame('76.12', $quote->tax_total);
        $this->assertSame('0.00', $quote->discount);
        $this->assertSame('499.00', $quote->total);
    }

    public function test_quantity_three_intra_state_invoice_splits_cgst_and_sgst(): void
    {
        $invoice = $this->issuePricedLine('Delhi', 'Delhi', [
            'description' => 'Counted service',
            'qty' => 3,
            'unit_price_ex_gst' => 1000,
            'gst_rate' => 18,
            'sac_code' => '998313',
        ]);

        $line = $invoice->items->first();
        $this->assertSame(3, $line->qty);
        $this->assertSame(3000.0, (float) $line->taxable_value);
        $this->assertSame(540.0, (float) $line->tax_total);
        $this->assertSame(270.0, (float) $line->cgst);
        $this->assertSame(270.0, (float) $line->sgst);
        $this->assertSame(0.0, (float) $line->igst);
        $this->assertSame(3540.0, (float) $line->line_total);
        $this->assertSame(270.0, (float) $invoice->cgst);
        $this->assertSame(270.0, (float) $invoice->sgst);
        $this->assertSame(0.0, (float) $invoice->igst);
        $this->assertSame(3540.0, (float) $invoice->invoice_value);
        $this->assertNull($invoice->finance_journal_id);

        $payload = $this->pdfPayload($invoice);
        $this->assertSame(3, $payload->lines[0]['qty']);
        $this->assertSame('3000.00', $payload->lines[0]['taxableValue']);
        $this->assertSame('540.00', $payload->lines[0]['taxTotal']);
        $this->assertSame('270.00', $payload->lines[0]['cgst']);
        $this->assertSame('270.00', $payload->lines[0]['sgst']);
        $this->assertSame('0.00', $payload->lines[0]['igst']);
        $this->assertSame('3540.00', $payload->lines[0]['lineTotal']);
        $this->assertSame('3540.00', $payload->invoiceValue);

        $payment = $this->payments->recordPayment($this->customer, 1000, 'Cash', now(), $this->admin, idempotencyKey: 'qty-3-pay');
        $this->payments->allocatePayment($payment, $invoice, 1000, $this->admin, 'qty-3-alloc');

        $this->assertSame(2540.0, $this->payments->outstandingForInvoice($invoice->fresh()));
    }

    public function test_quantity_three_inter_state_invoice_uses_igst(): void
    {
        $invoice = $this->issuePricedLine('Karnataka', 'Karnataka', [
            'description' => 'Counted service',
            'qty' => 3,
            'unit_price_ex_gst' => 1000,
            'gst_rate' => 18,
            'sac_code' => '998313',
        ]);

        $line = $invoice->items->first();
        $this->assertSame(3, $line->qty);
        $this->assertSame(540.0, (float) $line->igst);
        $this->assertSame(0.0, (float) $line->cgst);
        $this->assertSame(0.0, (float) $line->sgst);
        $this->assertSame(540.0, (float) $invoice->igst);
        $this->assertSame(0.0, (float) $invoice->cgst);
        $this->assertSame(0.0, (float) $invoice->sgst);
        $this->assertSame(3540.0, (float) $invoice->invoice_value);

        $payload = $this->pdfPayload($invoice);
        $this->assertSame(3, $payload->lines[0]['qty']);
        $this->assertSame('540.00', $payload->lines[0]['igst']);
        $this->assertSame('0.00', $payload->lines[0]['cgst']);
        $this->assertSame('0.00', $payload->lines[0]['sgst']);
    }

    public function test_quantity_two_flat_discount_taxes_the_reduced_taxable_value(): void
    {
        $quote = $this->quotes->createQuote(
            $this->customer,
            $this->branch,
            [[
                'description' => 'Discounted service',
                'qty' => 2,
                'unit_price_ex_gst' => 1000,
                'discount' => 100,
                'gst_rate' => 18,
                'sac_code' => '998313',
            ]],
            $this->admin,
            billingState: 'Delhi',
            placeOfSupplyState: 'Delhi',
        );

        $line = $quote->lines->first();
        $this->assertSame(2, $line->qty);
        $this->assertSame('1000.00', $line->unit_price_ex_gst);
        $this->assertSame('100.00', $line->discount);
        $this->assertSame('1900.00', $line->taxable_value);
        $this->assertSame('342.00', $line->tax_total);
        $this->assertSame('2242.00', $line->line_total);

        $order = $this->quotes->convertToOrder($quote, $this->admin);
        $orderLine = $order->lines->first();
        $this->assertSame(2, $orderLine->qty);
        $this->assertSame('1900.00', $orderLine->taxable_value);
        $this->assertSame('342.00', $orderLine->tax_total);

        $invoice = $this->invoices->issueFromServiceOrder($order->fresh(['lines']), $this->admin)->fresh(['items']);
        $invoiceLine = $invoice->items->first();
        $this->assertSame(2, $invoiceLine->qty);
        $this->assertSame(1900.0, (float) $invoiceLine->taxable_value);
        $this->assertSame(342.0, (float) $invoiceLine->tax_total);
        $this->assertSame(171.0, (float) $invoiceLine->cgst);
        $this->assertSame(171.0, (float) $invoiceLine->sgst);
        $this->assertSame(0.0, (float) $invoiceLine->igst);
    }

    public function test_multiple_lines_footer_matches_sum_of_rounded_lines(): void
    {
        $quote = $this->quotes->createQuote(
            $this->customer,
            $this->branch,
            [
                [
                    'description' => 'Three units',
                    'qty' => 3,
                    'unit_price_ex_gst' => 1000,
                    'gst_rate' => 18,
                    'sac_code' => '998313',
                ],
                [
                    'description' => 'Discounted pair',
                    'qty' => 2,
                    'unit_price_ex_gst' => 1000,
                    'discount' => 100,
                    'gst_rate' => 18,
                    'sac_code' => '998313',
                ],
            ],
            $this->admin,
            billingState: 'Delhi',
            placeOfSupplyState: 'Delhi',
        );

        $this->assertSame('5000.00', $quote->subtotal);
        $this->assertSame('100.00', $quote->discount);
        $this->assertSame('882.00', $quote->tax_total);
        $this->assertSame('5782.00', $quote->total);
        $this->assertSame(5782.0, (float) $quote->lines->sum(fn ($line) => (float) $line->line_total));
    }

    public function test_amc_and_custom_lines_accept_quantities_through_9999(): void
    {
        $this->actingAs($this->admin)->post(route('service-pos.quotes.store'), $this->quotePayload([
            ['service_item_id' => $this->amcItem->id, 'qty' => 9999],
            [
                'description' => 'Custom counted service',
                'qty' => 9999,
                'unit_price_ex_gst' => 10,
                'gst_rate' => 18,
                'sac_code' => '998596',
            ],
        ], 'Delhi', 'Delhi'))->assertRedirect();

        $quote = ServiceQuote::query()->latest('id')->firstOrFail();
        $this->assertSame(9999, $quote->lines[0]->qty);
        $this->assertSame($this->amcItem->id, $quote->lines[0]->service_item_id);
        $this->assertSame('847415.25', $quote->lines[0]->taxable_value);
        $this->assertSame(9999, $quote->lines[1]->qty);
        $this->assertSame('99990.00', $quote->lines[1]->taxable_value);
        $this->assertSame('947405.25', $quote->subtotal);
    }

    public function test_admin_can_create_quote_with_quantity_above_one_and_agent_cannot(): void
    {
        $this->actingAs($this->agent)->post(route('service-pos.quotes.store'), $this->quotePayload([
            ['service_item_id' => $this->rdItem->id, 'qty' => 4],
        ]))->assertForbidden();
        $this->assertSame(0, ServiceQuote::query()->count());

        $this->actingAs($this->admin)->post(route('service-pos.quotes.store'), $this->quotePayload([
            [
                'service_item_id' => $this->rdItem->id,
                'qty' => 4,
                'unit_price_ex_gst' => 1000,
                'gst_rate' => 18,
            ],
        ], 'Delhi', 'Delhi'))->assertRedirect();

        $quote = ServiceQuote::query()->firstOrFail();
        $this->assertSame(4, $quote->lines->first()->qty);
        $this->assertSame('4000.00', $quote->lines->first()->taxable_value);
        $this->assertSame('4720.00', $quote->total);

        $this->actingAs($this->admin)->post(route('service-pos.quotes.convert', $quote))->assertRedirect();
        $order = ServiceOrder::query()->where('quote_id', $quote->id)->firstOrFail();
        $this->assertSame(4, $order->lines->first()->qty);
        $this->assertSame('4000.00', $order->lines->first()->taxable_value);
        $this->assertSame('4720.00', $order->total);
    }

    public function test_invalid_quantities_do_not_persist_a_quote(): void
    {
        foreach ([0, '', '1.5', -1, 10000, 1.5] as $qty) {
            $this->actingAs($this->admin)->post(route('service-pos.quotes.store'), $this->quotePayload([
                [
                    'description' => 'Rejected quantity',
                    'qty' => $qty,
                    'unit_price_ex_gst' => 1000,
                    'gst_rate' => 18,
                    'sac_code' => '998313',
                ],
            ]))->assertSessionHasErrors('lines.0.qty');
        }

        $this->actingAs($this->admin)->post(route('service-pos.quotes.store'), $this->quotePayload([
            [
                'description' => 'Blank quantity',
                'unit_price_ex_gst' => 1000,
                'gst_rate' => 18,
                'sac_code' => '998313',
            ],
        ]))->assertSessionHasErrors('lines.0.qty');

        $this->assertSame(0, ServiceQuote::query()->count());
        $this->assertSame(0, ServiceQuoteLine::query()->count());
    }

    public function test_monetary_overflow_is_rejected_without_persisting_a_quote(): void
    {
        $accepted = $this->quotes->createQuote(
            $this->customer,
            $this->branch,
            [[
                'description' => 'At the line total ceiling',
                'qty' => 1,
                'unit_price_ex_gst' => 8474576271.18,
                'gst_rate' => 18,
                'sac_code' => '998313',
            ]],
            $this->admin,
            billingState: 'Delhi',
            placeOfSupplyState: 'Delhi',
        );
        $this->assertSame('8474576271.18', $accepted->lines->first()->taxable_value);
        $this->assertSame('1525423728.81', $accepted->lines->first()->tax_total);
        $this->assertSame('9999999999.99', $accepted->lines->first()->line_total);
        $this->assertSame(1, ServiceQuote::query()->count());

        $this->assertQuoteRejected([
            'description' => 'Line total rounds over the ceiling',
            'qty' => 1,
            'unit_price_ex_gst' => 8474576271.19,
            'gst_rate' => 18,
            'sac_code' => '998313',
        ], 'lines.0.qty', 'Line total');

        $this->assertQuoteRejected([
            'description' => 'Subtotal rounds over the ceiling',
            'qty' => 3,
            'unit_price_ex_gst' => 3333333333.34,
            'gst_rate' => 0,
            'sac_code' => '998313',
        ], 'lines.0.qty', 'Line subtotal');

        $this->assertQuoteRejected([
            'description' => 'Subtotal at the ceiling still overflows once GST is added',
            'qty' => 3,
            'unit_price_ex_gst' => 3333333333.33,
            'gst_rate' => 18,
            'sac_code' => '998313',
        ], 'lines.0.qty', 'Line total');

        $this->assertQuoteRejected([
            'description' => 'Taxable value overflows',
            'qty' => 2,
            'unit_price_ex_gst' => 5000000000,
            'gst_rate' => 0,
            'sac_code' => '998313',
        ], 'lines.0.qty', 'Taxable value');

        $this->assertServiceRejected([[
            'description' => 'Tax amount overflows',
            'qty' => 1,
            'unit_price_ex_gst' => 6000000000,
            'gst_rate' => 200,
            'sac_code' => '998313',
        ]], 'lines.0.gst_rate');

        $this->assertServiceRejected([
            [
                'description' => 'Header line A',
                'qty' => 1,
                'unit_price_ex_gst' => 6000000000,
                'gst_rate' => 0,
                'sac_code' => '998313',
            ],
            [
                'description' => 'Header line B',
                'qty' => 1,
                'unit_price_ex_gst' => 6000000000,
                'gst_rate' => 0,
                'sac_code' => '998313',
            ],
        ], 'lines');

        $this->actingAs($this->admin)->post(route('service-pos.quotes.store'), $this->quotePayload([
            [
                'description' => 'HTTP line total overflow',
                'qty' => 1,
                'unit_price_ex_gst' => 8474576271.19,
                'gst_rate' => 18,
                'sac_code' => '998313',
            ],
        ]))->assertSessionHasErrors('lines.0.qty');

        $this->assertSame(1, ServiceQuote::query()->count());
        $this->assertSame(1, ServiceQuoteLine::query()->count());
    }

    public function test_service_layer_rejects_fractional_quantity_and_preserves_omitted_quantity(): void
    {
        $this->assertServiceRejected([[
            'description' => 'Fractional',
            'qty' => 1.5,
            'unit_price_ex_gst' => 100,
            'gst_rate' => 18,
            'sac_code' => '998313',
        ]], 'lines.0.qty');

        $quote = $this->quotes->createQuote(
            $this->customer,
            $this->branch,
            [['service_item_id' => $this->rdItem->id]],
            $this->admin,
            billingState: 'Delhi',
            placeOfSupplyState: 'Delhi',
        );

        $this->assertSame(1, $quote->lines->first()->qty);
        $this->assertSame('499.00', $quote->total);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function assertQuoteRejected(array $line, string $errorKey, string $message): void
    {
        $before = ServiceQuote::query()->count();
        $this->actingAs($this->admin)->post(route('service-pos.quotes.store'), $this->quotePayload([$line]))
            ->assertSessionHasErrors($errorKey);

        $error = session('errors')->get($errorKey)[0];
        $this->assertStringContainsString($message, $error);
        $this->assertSame($before, ServiceQuote::query()->count());
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertServiceRejected(array $lines, string $errorKey): void
    {
        $quotesBefore = ServiceQuote::query()->count();
        $linesBefore = ServiceQuoteLine::query()->count();

        try {
            $this->quotes->createQuote(
                $this->customer,
                $this->branch,
                $lines,
                $this->admin,
                billingState: 'Delhi',
                placeOfSupplyState: 'Delhi',
            );
            $this->fail('Expected the service layer to reject the line.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($errorKey, $exception->errors());
        }

        $this->assertSame($quotesBefore, ServiceQuote::query()->count());
        $this->assertSame($linesBefore, ServiceQuoteLine::query()->count());
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function issuePricedLine(string $billingState, string $placeOfSupplyState, array $line)
    {
        $quote = $this->quotes->createQuote(
            $this->customer,
            $this->branch,
            [$line],
            $this->admin,
            billingState: $billingState,
            placeOfSupplyState: $placeOfSupplyState,
        );
        $order = $this->quotes->convertToOrder($quote, $this->admin);
        $this->assertSame($quote->lines->first()->qty, $order->lines->first()->qty);
        $this->assertSame($quote->lines->first()->taxable_value, $order->lines->first()->taxable_value);
        $this->assertSame($quote->lines->first()->tax_total, $order->lines->first()->tax_total);
        $this->assertSame($quote->lines->first()->line_total, $order->lines->first()->line_total);

        return $this->invoices->issueFromServiceOrder($order->fresh(['lines']), $this->admin)->fresh(['items']);
    }

    private function pdfPayload($invoice): StatutoryInvoicePdfPayload
    {
        $method = new ReflectionMethod(StatutoryDocumentService::class, 'payloadFromInvoice');

        return $method->invoke(app(StatutoryDocumentService::class), $invoice->fresh(['items']));
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function quotePayload(array $lines, string $billingState = 'Karnataka', string $placeOfSupplyState = 'Karnataka'): array
    {
        return [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Acceptance Customer',
            'customer_phone' => '9999900142',
            'billing_state' => $billingState,
            'place_of_supply_state' => $placeOfSupplyState,
            'idempotency_key' => (string) Str::uuid(),
            'lines' => $lines,
        ];
    }
}
