<?php

namespace Tests\Feature\Finance;

use App\Enums\ServiceOrderPaymentStatus;
use App\Enums\ServiceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\PaymentAllocation;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\ServicePos\ServicePaymentService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CompanyReceivablesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
    }

    private InventoryBranch $branch;

    public function test_agent_cannot_open_receivables(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)->get(route('finance.receivables.index'))->assertForbidden();
    }

    public function test_open_receivables_group_pan_branches_and_ignore_checkout_tender(): void
    {
        $delhi = InventoryCustomer::query()->create([
            'name' => 'ACME DEVICES DELHI',
            'phone' => '9812001001',
            'gstin' => '07AAACD4387Q1Z0',
        ]);
        $rajasthan = InventoryCustomer::query()->create([
            'name' => 'ACME DEVICES RAJASTHAN',
            'phone' => '9812001002',
            'gstin' => '08AAACD4387Q1Z0',
        ]);
        $other = InventoryCustomer::query()->create([
            'name' => 'OTHER TRADERS',
            'phone' => '9812001999',
            'gstin' => '07AAGCG1234A1Z5',
        ]);

        $pos = $this->invoice('INV-ACME-POS', StatutoryInvoiceChannel::DeskPos, $delhi, 1000, '2026-05-02 06:30:00', 'CASH-TENDER-NOT-PAYMENT');
        $service = $this->invoice('INV-ACME-SVC', StatutoryInvoiceChannel::DeskService, $rajasthan, 500, '2026-06-01 06:30:00');
        $partial = $this->invoice('INV-OTHER-PART', StatutoryInvoiceChannel::DeskPos, $other, 400, '2026-04-10 06:30:00');
        $paid = $this->invoice('INV-OTHER-PAID', StatutoryInvoiceChannel::DeskService, $other, 200, '2026-04-11 06:30:00');
        $this->invoice('INV-BOX-SKIP', StatutoryInvoiceChannel::RadiumBoxCom, $other, 900, '2026-04-12 06:30:00');

        $this->allocate($delhi, $partial, 100);
        $this->allocate($other, $paid, 200);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $page = $this->actingAs($this->admin)->get(route('finance.receivables.index'));

        $allocationQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'payment_allocations'))
            ->count();
        DB::disableQueryLog();

        $page->assertOk();
        $page->assertSee('Receivables', false);
        $page->assertSee('Outstanding balances across Desk POS Product and Desk Service statutory invoices.', false);
        $page->assertDontSee('Service receivables', false);
        $page->assertSee('INV-ACME-POS', false);
        $page->assertSee('INV-ACME-SVC', false);
        $page->assertSee('INV-OTHER-PART', false);
        $page->assertDontSee('INV-OTHER-PAID', false);
        $page->assertDontSee('INV-BOX-SKIP', false);
        $page->assertDontSee('CASH-TENDER-NOT-PAYMENT', false);
        $page->assertSee('2 GSTINs', false);
        $page->assertSee('07AAACD4387Q1Z0', false);
        $page->assertSee('08AAACD4387Q1Z0', false);
        $page->assertSee('1 POS · 1 Service', false);
        $page->assertSee('data-company-key="pan:AAACD4387Q"', false);
        $page->assertSee('data-company-outstanding="1500.00"', false);
        $page->assertSee('data-receivables-companies>2', false);
        $page->assertSee('data-receivables-open-invoices>3', false);
        $page->assertSee('data-receivables-outstanding>₹1,800.00', false);
        $page->assertSee('data-record-payment-scope="company"', false);
        $page->assertSee('data-record-payment-scope="invoice"', false);
        $page->assertSee('data-invoice-id="'.$pos->id.'"', false);
        $page->assertSee('data-invoice-id="'.$service->id.'"', false);
        $page->assertSee('"customer_id":'.$delhi->id, false);
        $page->assertSee('"customer_id":'.$rajasthan->id, false);
        $page->assertSee('id="recordPaymentModal"', false);
        $page->assertSee('title="Record payment"', false);
        $page->assertSee('aria-label="Record payment"', false);
        $page->assertSee('finance-pay-dot--unpaid', false);
        $page->assertSee('finance-pay-dot--partial', false);
        $page->assertSee('#dc2626', false);
        $page->assertSee('#d97706', false);
        $page->assertSee('#16a34a', false);
        $page->assertSee('/finance/customer-ledger?customer_id='.$delhi->id, false);
        $this->assertGreaterThanOrEqual(1, $allocationQueries);
        $this->assertLessThanOrEqual(2, $allocationQueries);

        $this->actingAs($this->admin)
            ->get(route('finance.receivables.index', ['channel' => 'desk_service']))
            ->assertOk()
            ->assertSee('INV-ACME-SVC', false)
            ->assertDontSee('INV-ACME-POS', false)
            ->assertDontSee('INV-OTHER-PAID', false);

        $this->actingAs($this->admin)
            ->get(route('finance.receivables.index', ['status' => 'unpaid']))
            ->assertOk()
            ->assertSee('INV-ACME-POS', false)
            ->assertDontSee('INV-OTHER-PART', false);

        $this->actingAs($this->admin)
            ->get(route('finance.receivables.index', ['status' => 'partial']))
            ->assertOk()
            ->assertSee('INV-OTHER-PART', false)
            ->assertDontSee('INV-ACME-POS', false);

        $this->actingAs($this->admin)
            ->get(route('finance.receivables.index', ['status' => 'all']))
            ->assertOk()
            ->assertSee('INV-OTHER-PAID', false)
            ->assertSee('data-receivables-outstanding>₹1,800.00', false);

        $this->actingAs($this->admin)
            ->get(route('finance.receivables.index', ['q' => 'ACME']))
            ->assertOk()
            ->assertSee('INV-ACME-POS', false)
            ->assertSee('INV-ACME-SVC', false)
            ->assertDontSee('INV-OTHER-PART', false);
    }

    public function test_own_pan_internal_branch_transfers_are_excluded_until_requested(): void
    {
        $this->configureLocationSellerIdentity();

        $external = InventoryCustomer::query()->create([
            'name' => 'OUTSIDE TRADERS',
            'phone' => '9812111101',
            'gstin' => '07AAGCG1234A1Z5',
        ]);
        $internal = InventoryCustomer::query()->create([
            'name' => 'Phil Technologies Mumbai',
            'phone' => '9812111102',
            'gstin' => '27AAICP1128M1Z7',
        ]);
        $notAGstin = InventoryCustomer::query()->create([
            'name' => 'PAN TEXT ONLY',
            'phone' => '9812111103',
            'gstin' => 'AAICP1128M',
        ]);

        $this->invoice('INV-EXT-OPEN', StatutoryInvoiceChannel::DeskPos, $external, 1000, '2026-05-02 06:30:00');
        $this->invoice('INV-INT-BRANCH', StatutoryInvoiceChannel::DeskPos, $internal, 500, '2026-05-03 06:30:00');
        $this->invoice('INV-NOT-GSTIN', StatutoryInvoiceChannel::DeskService, $notAGstin, 80, '2026-05-04 06:30:00');

        $hidden = $this->actingAs($this->admin)->get(route('finance.receivables.index'));
        $hidden->assertOk();
        $hidden->assertSee('INV-EXT-OPEN', false);
        $hidden->assertSee('INV-NOT-GSTIN', false);
        $hidden->assertDontSee('INV-INT-BRANCH', false);
        $hidden->assertDontSee('Phil Technologies Mumbai', false);
        $hidden->assertDontSee('badge text-bg-light border fw-normal ms-1">Internal transfer', false);
        $hidden->assertSee('Include internal transfers', false);
        $hidden->assertSee('name="include_internal" value="1"', false);
        $hidden->assertSee('data-receivables-companies>2', false);
        $hidden->assertSee('data-receivables-open-invoices>2', false);
        $hidden->assertSee('data-receivables-billed>₹1,080.00', false);
        $hidden->assertSee('data-receivables-allocated>₹0.00', false);
        $hidden->assertSee('data-receivables-outstanding>₹1,080.00', false);

        $shown = $this->actingAs($this->admin)->get(route('finance.receivables.index', ['include_internal' => 1]));
        $shown->assertOk();
        $html = $shown->getContent();
        $this->assertStringContainsString('INV-INT-BRANCH', $html);
        $this->assertStringContainsString('Phil Technologies Mumbai', $html);
        $this->assertStringContainsString('badge text-bg-light border fw-normal ms-1">Internal transfer', $html);
        $this->assertStringContainsString('id="receivables-include-internal" checked', $html);
        $shown->assertSee('data-receivables-companies>3', false);
        $shown->assertSee('data-receivables-open-invoices>3', false);
        $shown->assertSee('data-receivables-billed>₹1,580.00', false);
        $shown->assertSee('data-receivables-allocated>₹0.00', false);
        $shown->assertSee('data-receivables-outstanding>₹1,580.00', false);

        $externalAt = strpos($html, 'OUTSIDE TRADERS');
        $internalAt = strpos($html, 'Phil Technologies Mumbai');
        $this->assertNotFalse($externalAt);
        $this->assertNotFalse($internalAt);
        $this->assertGreaterThan($externalAt, $internalAt);
        $this->assertStringNotContainsString('Internal transfer', substr($html, $externalAt, $internalAt - $externalAt));
    }

    public function test_companies_paginate_without_dropping_the_outstanding_total(): void
    {
        foreach (range(1, 26) as $index) {
            $customer = InventoryCustomer::query()->create([
                'name' => sprintf('DEALER %02d', $index),
                'phone' => sprintf('980000%04d', $index),
            ]);
            $this->invoice(
                sprintf('INV-PAGE-%02d', $index),
                StatutoryInvoiceChannel::DeskPos,
                $customer,
                1000 - $index,
                '2026-07-01 06:30:00',
            );
        }

        $first = $this->actingAs($this->admin)->get(route('finance.receivables.index'));
        $first->assertOk();
        $first->assertSee('DEALER 01', false);
        $first->assertDontSee('DEALER 26', false);
        $first->assertSee('data-receivables-companies>26', false);
        $first->assertSee('data-receivables-outstanding>₹25,649.00', false);

        $second = $this->actingAs($this->admin)->get(route('finance.receivables.index', ['page' => 2]));
        $second->assertOk();
        $second->assertSee('DEALER 26', false);
        $second->assertDontSee('DEALER 01', false);
        $second->assertSee('data-receivables-outstanding>₹25,649.00', false);
    }

    private function invoice(
        string $number,
        StatutoryInvoiceChannel $channel,
        InventoryCustomer $customer,
        float $value,
        string $issuedAt,
        ?string $tender = null,
    ): StatutoryInvoice {
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => $number,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => $channel,
            'source_type' => StatutoryInvoiceSourceType::External,
            'source_id' => $number,
            'idempotency_key' => 'receivables-'.$number,
            'buyer_name' => $customer->name,
            'buyer_phone' => $customer->phone,
            'buyer_gstin' => $customer->gstin,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'taxable_value' => $value,
            'tax_total' => 0,
            'invoice_value' => $value,
            'payment_method' => $tender !== null ? 'Cash' : null,
            'payment_reference' => $tender,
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
            'subtotal' => $value,
            'tax_total' => 0,
            'discount' => 0,
            'total' => $value,
            'statutory_invoice_id' => $invoice->id,
            'created_by' => $this->admin->id,
        ]);

        return $invoice;
    }

    private function allocate(InventoryCustomer $customer, StatutoryInvoice $invoice, float $amount): void
    {
        $payment = app(ServicePaymentService::class)->recordPayment(
            customer: $customer,
            amount: $amount,
            method: 'Cash',
            paymentDate: new \DateTimeImmutable('2026-06-15'),
            actor: $this->admin,
            reference: 'ALLOC-'.$invoice->invoice_number,
        );

        app(ServicePaymentService::class)->allocatePayment(
            payment: $payment,
            invoice: $invoice,
            amount: $amount,
            actor: $this->admin,
        );

        $this->assertSame($amount, round((float) PaymentAllocation::query()->where('statutory_invoice_id', $invoice->id)->sum('amount'), 2));
    }
}
