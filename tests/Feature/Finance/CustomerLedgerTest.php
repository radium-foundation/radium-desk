<?php

namespace Tests\Feature\Finance;

use App\Enums\InventorySaleStatus;
use App\Enums\ServiceOrderPaymentStatus;
use App\Enums\ServiceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\CustomerPayment;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventoryUserBranch;
use App\Models\PaymentAllocation;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\Finance\CustomerLedgerService;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Services\ServicePos\ServicePaymentService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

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

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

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

    public function test_admin_can_open_customer_ledger_and_agent_cannot(): void
    {
        $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.index'))
            ->assertOk()
            ->assertSee('Customer Ledger', false)
            ->assertSee('Search by name, phone, or GSTIN', false);

        $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.export'))
            ->assertNotFound();

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->get(route('finance.customer-ledger.index'))
            ->assertForbidden();

        $this->actingAs($agent)
            ->get(route('finance.customer-ledger.export'))
            ->assertForbidden();
    }

    public function test_customer_search_matches_name_phone_or_gstin(): void
    {
        InventoryCustomer::query()->create([
            'name' => 'GRACE INFOLINE',
            'phone' => '9810001001',
            'gstin' => '07AAGCG1234A1Z5',
        ]);
        InventoryCustomer::query()->create([
            'name' => 'PRASHAD COMPUTERS',
            'phone' => '9810001002',
            'gstin' => '07AABCP5678B1Z8',
        ]);
        InventoryCustomer::query()->create([
            'name' => 'SUN TECHNOLOGIES',
            'phone' => '9810001003',
            'gstin' => '07AADCS9012C1Z2',
        ]);

        $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.index', ['q' => 'grace']))
            ->assertOk()
            ->assertSee('GRACE INFOLINE', false)
            ->assertDontSee('PRASHAD COMPUTERS', false)
            ->assertDontSee('SUN TECHNOLOGIES', false);

        $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.index', ['q' => '9810001003']))
            ->assertOk()
            ->assertSee('SUN TECHNOLOGIES', false)
            ->assertDontSee('GRACE INFOLINE', false);

        $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.index', ['q' => '07AABCP5678B1Z8']))
            ->assertOk()
            ->assertSee('PRASHAD COMPUTERS', false)
            ->assertDontSee('SUN TECHNOLOGIES', false);
    }

    public function test_unique_customer_search_opens_that_ledger(): void
    {
        InventoryCustomer::query()->create([
            'name' => 'GRACE INFOLINE',
            'phone' => '9810001001',
            'gstin' => '07AAGCG1234A1Z5',
        ]);
        InventoryCustomer::query()->create([
            'name' => 'SUN TECHNOLOGIES',
            'phone' => '9810001003',
            'gstin' => '07AADCS9012C1Z2',
        ]);

        $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.index', ['q' => 'GRACE INFOLINE']))
            ->assertOk()
            ->assertSee('data-ledger-opening', false)
            ->assertSee('onchange="this.form.submit()"', false)
            ->assertSee('flex-wrap', false)
            ->assertSee('class="btn btn-outline-secondary px-3">Filter</button>', false)
            ->assertDontSee('Search by name, phone, or GSTIN, then choose a company or customer.', false);
    }

    public function test_fy_channel_opening_running_balance_record_payment_and_csv(): void
    {
        $customer = [
            'name' => 'GRACE INFOLINE',
            'phone' => '9811100100',
        ];

        $prior = $this->completeSale('ledger-prior', $customer, 'TENDER-PRIOR-FY');
        $partial = $this->completeSale('ledger-partial', $customer, 'TENDER-PARTIAL-FY');
        $paid = $this->completeSale('ledger-paid', $customer, 'TENDER-PAID-FY');
        $tenderOnly = $this->completeSale('ledger-tender', $customer, 'TENDER-ONLY-NOT-CREDIT');
        $cancelled = $this->completeSale('ledger-cancelled', $customer, 'TENDER-CANCELLED-FY');
        $other = $this->completeSale('ledger-sun', [
            'name' => 'SUN TECHNOLOGIES',
            'phone' => '9811100200',
        ], 'TENDER-SUN');

        $grace = $prior->customer;
        $this->assertNotNull($grace);
        $this->assertSame($grace->id, $partial->customer_id);
        $this->assertNotSame($grace->id, $other->customer_id);

        $this->issuedAt($prior->statutoryInvoice, '2025-12-01 06:30:00');
        $this->issuedAt($partial->statutoryInvoice, '2026-05-10 06:30:00');
        $this->issuedAt($paid->statutoryInvoice, '2026-06-01 06:30:00');
        $this->issuedAt($tenderOnly->statutoryInvoice, '2026-09-01 06:30:00');
        $this->issuedAt($cancelled->statutoryInvoice, '2026-08-01 06:30:00');
        DB::table('statutory_invoices')->where('id', $cancelled->statutoryInvoice->id)->update([
            'status' => StatutoryInvoiceStatus::Cancelled->value,
        ]);

        $service = $this->serviceInvoice($grace, 'INV-SVC-GRACE-500', '2026-07-01 06:30:00', 500.00);

        $partialValue = round((float) $partial->statutoryInvoice->invoice_value, 2);
        $paidValue = round((float) $paid->statutoryInvoice->invoice_value, 2);
        $tenderValue = round((float) $tenderOnly->statutoryInvoice->invoice_value, 2);
        $priorValue = round((float) $prior->statutoryInvoice->invoice_value, 2);
        $serviceValue = 500.00;

        $partialPayment = $this->allocate($grace, $partial->statutoryInvoice, 40.00, 'FIN-GRACE-40', '2026-05-12');
        $paidPayment = $this->allocate($grace, $paid->statutoryInvoice, $paidValue, 'FIN-GRACE-PAID', '2026-06-02');

        $this->assertSame(0, PaymentAllocation::query()
            ->where('statutory_invoice_id', $tenderOnly->statutoryInvoice->id)
            ->count());

        $posBilled = round($partialValue + $paidValue + $tenderValue, 2);
        $posReceived = round(40 + $paidValue, 2);
        $currentBilled = round($posBilled + $serviceValue, 2);
        $currentReceived = $posReceived;
        $currentClosing = round($priorValue + $currentBilled - $currentReceived, 2);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $current = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $grace->id,
            'fy' => '2026-27',
            'channel' => 'all',
        ]));

        $allocationQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'payment_allocations'))
            ->count();
        $this->assertGreaterThanOrEqual(1, $allocationQueries);
        $this->assertLessThanOrEqual(3, $allocationQueries);

        $current->assertOk();
        $html = $current->getContent();
        $this->assertStringContainsString('data-ledger-opening>'.$this->inr($priorValue), $html);
        $this->assertStringContainsString('data-ledger-billed>'.$this->inr($currentBilled), $html);
        $this->assertStringContainsString('data-ledger-received>'.$this->inr($currentReceived), $html);
        $this->assertStringContainsString('data-ledger-closing>'.$this->inr($currentClosing), $html);
        $this->assertStringContainsString($partial->statutoryInvoice->invoice_number, $html);
        $this->assertStringContainsString($service->invoice_number, $html);
        $this->assertStringContainsString('POS Product', $html);
        $this->assertStringContainsString('POS Service', $html);
        $this->assertStringContainsString($partialPayment->payment_number, $html);
        $this->assertStringContainsString('FIN-GRACE-40', $html);
        $this->assertStringContainsString('Cash · FIN-GRACE-40', $html);
        $this->assertStringNotContainsString('TENDER-ONLY-NOT-CREDIT', $html);
        $this->assertStringNotContainsString('TENDER-PARTIAL-FY', $html);
        $this->assertStringNotContainsString('TENDER-PAID-FY', $html);
        $this->assertStringNotContainsString('TENDER-PRIOR-FY', $html);
        $this->assertStringNotContainsString(
            'data-ledger-voucher="'.$cancelled->statutoryInvoice->invoice_number.'"',
            $html,
        );
        $this->assertStringNotContainsString(
            'data-ledger-voucher="'.$other->statutoryInvoice->invoice_number.'"',
            $html,
        );
        $this->assertStringNotContainsString(
            'data-ledger-voucher="'.$prior->statutoryInvoice->invoice_number.'"',
            $html,
        );

        $partialTip = 'Partial Paid (₹40.00 / '.$this->inr($partialValue).')';
        $paidTip = 'Paid ('.$this->inr($paidValue).' / '.$this->inr($paidValue).')';
        $unpaidService = 'Unpaid (₹0.00 / '.$this->inr($serviceValue).')';
        $this->assertStringContainsString('customer-ledger-dot customer-ledger-dot--partial" title="'.$partialTip.'"', $html);
        $this->assertStringContainsString('customer-ledger-dot customer-ledger-dot--paid" title="'.$paidTip.'"', $html);
        $this->assertStringContainsString('customer-ledger-dot customer-ledger-dot--unpaid" title="'.$unpaidService.'"', $html);
        $this->assertStringContainsString('.customer-ledger-dot--paid { background: #16a34a; }', $html);
        $this->assertStringContainsString('.customer-ledger-dot--partial { background: #d97706; }', $html);
        $this->assertStringContainsString('.customer-ledger-dot--unpaid { background: #dc2626; }', $html);

        $running = $priorValue;
        $steps = [
            [$partial->statutoryInvoice->invoice_number, $partialValue, 0.0],
            [$partialPayment->payment_number, 0.0, 40.0],
            [$paid->statutoryInvoice->invoice_number, $paidValue, 0.0],
            [$paidPayment->payment_number, 0.0, $paidValue],
            [$service->invoice_number, $serviceValue, 0.0],
            [$tenderOnly->statutoryInvoice->invoice_number, $tenderValue, 0.0],
        ];
        foreach ($steps as [$voucher, $debit, $credit]) {
            $running = round($running + $debit - $credit, 2);
        }
        $ledgerStatement = app(CustomerLedgerService::class)->statement($grace, '2026-27', 'all');
        $ledgerVouchers = collect($ledgerStatement['entries'])->pluck('voucher')->all();
        $expectedVouchers = array_map(fn (array $step): string => $step[0], $steps);
        $this->assertSame($expectedVouchers, $ledgerVouchers);
        foreach ($ledgerStatement['entries'] as $index => $entry) {
            $this->assertSame($steps[$index][1], (float) $entry['debit']);
            $this->assertSame($steps[$index][2], (float) $entry['credit']);
        }
        $this->assertSame($currentClosing, round((float) $ledgerStatement['closing'], 2));
        $this->assertSame($currentClosing, $running);

        foreach ([$partial->statutoryInvoice, $service, $tenderOnly->statutoryInvoice] as $invoice) {
            $this->assertStringContainsString('data-invoice-id="'.$invoice->id.'"', $html);
            $this->assertStringContainsString('data-record-payment-scope="invoice"', $html);
        }
        $this->assertStringNotContainsString('data-invoice-id="'.$paid->statutoryInvoice->id.'"', $html);
        $this->assertStringContainsString('title="Record payment"', $html);
        $this->assertStringContainsString('aria-label="Record payment"', $html);
        $this->assertStringContainsString('id="recordPaymentModal"', $html);
        $this->assertStringContainsString('name="method"', $html);
        $this->assertStringContainsString('HDFC M', $html);
        $this->assertStringContainsString('HDFC D', $html);
        $this->assertStringContainsString('IndusInd', $html);
        $this->assertStringNotContainsString('>Record Payment<', $html);
        $serviceOrderId = ServiceOrder::query()->where('statutory_invoice_id', $service->id)->value('id');
        $this->assertNotNull($serviceOrderId);
        $this->assertStringContainsString('href="'.route('pos.sales.show', $partial).'"', $html);
        $this->assertStringContainsString('href="'.route('service-pos.orders.show', $serviceOrderId).'"', $html);

        $previous = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $grace->id,
            'fy' => '2025-26',
            'channel' => 'all',
        ]));
        $previous->assertOk();
        $previousHtml = $previous->getContent();
        $this->assertStringContainsString('data-ledger-opening>'.$this->inr(0), $previousHtml);
        $this->assertStringContainsString('data-ledger-billed>'.$this->inr($priorValue), $previousHtml);
        $this->assertStringContainsString('data-ledger-received>'.$this->inr(0), $previousHtml);
        $this->assertStringContainsString('data-ledger-closing>'.$this->inr($priorValue), $previousHtml);
        $this->assertStringContainsString($prior->statutoryInvoice->invoice_number, $previousHtml);
        $this->assertStringContainsString('01 Dec 2025', $previousHtml);
        $this->assertStringNotContainsString(
            'data-ledger-voucher="'.$partial->statutoryInvoice->invoice_number.'"',
            $previousHtml,
        );
        $this->assertStringNotContainsString('data-ledger-voucher="'.$partialPayment->payment_number.'"', $previousHtml);

        $all = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $grace->id,
            'fy' => 'all',
            'channel' => 'all',
        ]));
        $all->assertOk();
        $allHtml = $all->getContent();
        $allBilled = round($priorValue + $currentBilled, 2);
        $allClosing = round($allBilled - $currentReceived, 2);
        $this->assertStringContainsString('data-ledger-opening>'.$this->inr(0), $allHtml);
        $this->assertStringContainsString('data-ledger-billed>'.$this->inr($allBilled), $allHtml);
        $this->assertStringContainsString('data-ledger-received>'.$this->inr($currentReceived), $allHtml);
        $this->assertStringContainsString('data-ledger-closing>'.$this->inr($allClosing), $allHtml);
        $this->assertStringContainsString($prior->statutoryInvoice->invoice_number, $allHtml);
        $this->assertStringContainsString($service->invoice_number, $allHtml);

        $products = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $grace->id,
            'fy' => '2026-27',
            'channel' => 'desk_pos',
        ]));
        $products->assertOk();
        $productsHtml = $products->getContent();
        $productsClosing = round($priorValue + $posBilled - $posReceived, 2);
        $this->assertStringContainsString('data-ledger-opening>'.$this->inr($priorValue), $productsHtml);
        $this->assertStringContainsString('data-ledger-billed>'.$this->inr($posBilled), $productsHtml);
        $this->assertStringContainsString('data-ledger-received>'.$this->inr($posReceived), $productsHtml);
        $this->assertStringContainsString('data-ledger-closing>'.$this->inr($productsClosing), $productsHtml);
        $this->assertStringNotContainsString('data-ledger-voucher="'.$service->invoice_number.'"', $productsHtml);
        $this->assertStringContainsString('FIN-GRACE-40', $productsHtml);

        $services = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $grace->id,
            'fy' => '2026-27',
            'channel' => 'desk_service',
        ]));
        $services->assertOk();
        $servicesHtml = $services->getContent();
        $this->assertStringContainsString('data-ledger-opening>'.$this->inr(0), $servicesHtml);
        $this->assertStringContainsString('data-ledger-billed>'.$this->inr($serviceValue), $servicesHtml);
        $this->assertStringContainsString('data-ledger-received>'.$this->inr(0), $servicesHtml);
        $this->assertStringContainsString('data-ledger-closing>'.$this->inr($serviceValue), $servicesHtml);
        $this->assertStringContainsString($service->invoice_number, $servicesHtml);
        $this->assertStringNotContainsString(
            'data-ledger-voucher="'.$partial->statutoryInvoice->invoice_number.'"',
            $servicesHtml,
        );
        $this->assertStringNotContainsString('data-ledger-voucher="'.$partialPayment->payment_number.'"', $servicesHtml);

        $export = $this->actingAs($this->admin)->get(route('finance.customer-ledger.export', [
            'customer_id' => $grace->id,
            'fy' => '2026-27',
            'channel' => 'all',
        ]));
        $export->assertOk();
        $export->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $export->streamedContent();
        $this->assertStringContainsString('Date (IST)', $csv);
        $this->assertStringContainsString('Voucher / Invoice #', $csv);
        $this->assertStringContainsString('Running Balance', $csv);
        $this->assertStringContainsString('"Opening Balance","Opening Balance",,,,'.$this->plain($priorValue), $csv);
        $this->assertStringContainsString('"Closing Balance","Closing Balance",,,,'.$this->plain($currentClosing), $csv);
        $this->assertStringContainsString($partial->statutoryInvoice->invoice_number, $csv);
        $this->assertStringContainsString('POS Product', $csv);
        $this->assertStringContainsString('POS Service', $csv);
        $this->assertStringContainsString('Payment', $csv);
        $this->assertStringContainsString('FIN-GRACE-40', $csv);
        $this->assertStringContainsString($this->plain(40), $csv);
        $this->assertStringContainsString($service->invoice_number, $csv);
        $this->assertStringNotContainsString('TENDER-ONLY-NOT-CREDIT', $csv);
        $this->assertStringNotContainsString($cancelled->statutoryInvoice->invoice_number, $csv);
        $this->assertStringNotContainsString($other->statutoryInvoice->invoice_number, $csv);

        $productExport = $this->actingAs($this->admin)->get(route('finance.customer-ledger.export', [
            'customer_id' => $grace->id,
            'fy' => '2026-27',
            'channel' => 'desk_pos',
        ]));
        $productExport->assertOk();
        $this->assertStringNotContainsString($service->invoice_number, $productExport->streamedContent());
    }

    public function test_buyer_phone_fallback_does_not_take_another_customers_sale(): void
    {
        $grace = InventoryCustomer::query()->create([
            'name' => 'GRACE INFOLINE',
            'phone' => '9811100300',
            'gstin' => '07AAGCG1234A1Z5',
        ]);
        $sun = InventoryCustomer::query()->create([
            'name' => 'SUN TECHNOLOGIES',
            'phone' => '9811100400',
        ]);

        $phoneOnly = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-PHONE-ONLY-200',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::External,
            'source_id' => 'phone-only',
            'idempotency_key' => 'ledger-phone-only',
            'buyer_name' => 'GRACE INFOLINE',
            'buyer_phone' => $grace->phone,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'invoice_value' => '200.00',
            'taxable_value' => '169.49',
            'tax_total' => '30.51',
            'issued_at' => '2026-08-15 06:30:00',
        ]);

        $sunSale = InventorySale::query()->create([
            'sale_no' => 'POS-SUN-PHONE',
            'invoice_number' => 'INV-SUN-INTERNAL',
            'branch_id' => $this->branch->id,
            'customer_id' => $sun->id,
            'status' => InventorySaleStatus::Completed,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 18,
            'total' => 118,
            'payment_method' => 'Cash',
            'payment_reference' => 'TENDER-SUN-PHONE',
            'created_by' => $this->seller->id,
            'completed_at' => now(),
        ]);
        $stolen = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-SUN-OWNED',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::InventorySale,
            'source_id' => (string) $sunSale->id,
            'idempotency_key' => 'ledger-sun-owned',
            'inventory_sale_id' => $sunSale->id,
            'buyer_name' => 'GRACE INFOLINE',
            'buyer_phone' => $grace->phone,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'invoice_value' => '118.00',
            'taxable_value' => '100.00',
            'tax_total' => '18.00',
            'issued_at' => '2026-08-16 06:30:00',
        ]);

        $gracePage = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $grace->id,
            'fy' => '2026-27',
            'channel' => 'desk_pos',
        ]));
        $gracePage->assertOk();
        $gracePage->assertSee($phoneOnly->invoice_number, false);
        $gracePage->assertDontSee($stolen->invoice_number, false);
        $gracePage->assertSee('data-ledger-billed>'.$this->inr(200), false);

        $sunPage = $this->actingAs($this->admin)->get(route('finance.customer-ledger.index', [
            'customer_id' => $sun->id,
            'fy' => '2026-27',
            'channel' => 'desk_pos',
        ]));
        $sunPage->assertOk();
        $sunPage->assertSee($stolen->invoice_number, false);
        $sunPage->assertDontSee($phoneOnly->invoice_number, false);
    }

    private function inr(float $amount): string
    {
        return '₹'.number_format($amount, 2, '.', ',');
    }

    private function plain(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private function issuedAt(StatutoryInvoice $invoice, string $utc): void
    {
        DB::table('statutory_invoices')->where('id', $invoice->id)->update([
            'issued_at' => $utc,
        ]);
    }

    private function allocate(
        InventoryCustomer $customer,
        StatutoryInvoice $invoice,
        float $amount,
        string $reference,
        string $date,
    ): CustomerPayment {
        $payment = $this->payments->recordPayment(
            customer: $customer,
            amount: $amount,
            method: 'Cash',
            paymentDate: new \DateTimeImmutable($date),
            actor: $this->admin,
            reference: $reference,
        );

        $this->payments->allocatePayment(
            payment: $payment,
            invoice: $invoice,
            amount: $amount,
            actor: $this->admin,
        );

        return $payment->fresh() ?? $payment;
    }

    private function serviceInvoice(
        InventoryCustomer $customer,
        string $number,
        string $issuedAt,
        float $total,
    ): StatutoryInvoice {
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => $number,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::ServiceOrder,
            'source_id' => 'SVC-'.$number,
            'source_order_id' => 'SVC-'.$number,
            'idempotency_key' => 'ledger-service-'.$number,
            'buyer_name' => $customer->name,
            'buyer_phone' => $customer->phone,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'taxable_value' => $total,
            'tax_total' => 0,
            'invoice_value' => $total,
            'issued_at' => $issuedAt,
        ]);

        ServiceOrder::query()->create([
            'order_number' => 'SVC-'.$number,
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'buyer_name' => $customer->name,
            'buyer_phone' => $customer->phone,
            'status' => ServiceOrderStatus::Invoiced,
            'payment_status' => ServiceOrderPaymentStatus::Unpaid,
            'subtotal' => $total,
            'tax_total' => 0,
            'discount' => 0,
            'total' => $total,
            'statutory_invoice_id' => $invoice->id,
            'created_by' => $this->admin->id,
        ]);

        return $invoice;
    }

    /**
     * @param  array{name: string, phone: string, gstin?: string}  $customer
     */
    private function completeSale(string $key, array $customer, string $tender): InventorySale
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'LEDGER-'.$key,
            'name' => 'Ledger product '.$key,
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
            customer: $customer,
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
            ]],
            paymentMethod: 'Cash',
            actor: $this->seller,
            paymentReference: $tender,
            idempotencyKey: $key,
        );

        return $sale->fresh(['statutoryInvoice', 'customer']);
    }
}
