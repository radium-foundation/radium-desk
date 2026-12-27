<?php

namespace Tests\Feature\Finance;

use App\Enums\ServiceOrderPaymentStatus;
use App\Enums\ServiceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoicePaymentBackfillOutcome;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\CustomerPayment;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\InventoryProduct;
use App\Models\PaymentAllocation;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoicePaymentReconciliation;
use App\Models\User;
use App\Services\Finance\CustomerLedgerService;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Services\ServicePos\ServicePaymentService;
use App\Services\StatutoryInvoice\StatutoryInvoiceService;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinanceLumpSumPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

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
        ]);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
        $this->payments = app(ServicePaymentService::class);
    }

    public function test_lump_sum_bounds_allocation_idempotency_when_client_key_is_max_length(): void
    {
        $customer = $this->customer('LUMP IDEM MAX');
        $invoice = $this->deskInvoice($customer, 'INV-LUMP-IDEM', 50.00, '2026-05-01 06:30:00');
        $clientKey = str_repeat('z', 120);

        $this->actingAs($this->admin)
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '50.00',
                'method' => 'HDFC M',
                'reference' => 'UTR-IDEM-LUMP',
                'payment_date' => '2026-06-01',
                'idempotency_key' => $clientKey,
                'return_to' => '/finance/receivables',
                'allocations' => [
                    ['statutory_invoice_id' => $invoice->id, 'amount' => '50.00'],
                ],
            ])
            ->assertRedirect('/finance/receivables')
            ->assertSessionHas('status');

        $allocation = PaymentAllocation::query()->first();
        $this->assertNotNull($allocation);
        $this->assertStringStartsWith('lump-alloc:h:', (string) $allocation->idempotency_key);
        $this->assertLessThanOrEqual(120, strlen((string) $allocation->idempotency_key));
    }

    public function test_exact_multi_invoice_lump_sum_records_one_payment_and_two_allocations(): void
    {
        $customer = $this->customer('LUMP EXACT');
        $invoiceA = $this->deskInvoice($customer, 'INV-LUMP-A', 20.00, '2026-05-01 06:30:00');
        $invoiceB = $this->deskInvoice($customer, 'INV-LUMP-B', 30.00, '2026-05-02 06:30:00');

        $this->actingAs($this->admin)
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '50.00',
                'method' => 'HDFC M',
                'reference' => 'UTR-MULTI-1',
                'payment_date' => '2026-06-01',
                'return_to' => '/finance/receivables',
                'allocations' => [
                    ['statutory_invoice_id' => $invoiceA->id, 'amount' => '20.00'],
                    ['statutory_invoice_id' => $invoiceB->id, 'amount' => '30.00'],
                ],
            ])
            ->assertRedirect('/finance/receivables')
            ->assertSessionHas('status');

        $this->assertSame(1, CustomerPayment::query()->count());
        $this->assertSame(2, PaymentAllocation::query()->count());
        $payment = CustomerPayment::query()->first();
        $this->assertNotNull($payment);
        $this->assertSame('UTR-MULTI-1', $payment->reference);
        $this->assertSame(50.00, round((float) $payment->amount, 2));
        $this->assertSame(0.0, $this->payments->unallocatedForPayment($payment));
        $this->assertSame(0.0, $this->payments->outstandingForInvoice($invoiceA->fresh()));
        $this->assertSame(0.0, $this->payments->outstandingForInvoice($invoiceB->fresh()));
    }

    public function test_multi_invoice_lump_sum_with_advance_updates_customer_ledger(): void
    {
        $customer = $this->customer('LUMP ADVANCE');
        $invoiceA = $this->deskInvoice($customer, 'INV-ADV-A', 20.00, '2026-05-01 06:30:00');
        $invoiceB = $this->deskInvoice($customer, 'INV-ADV-B', 30.00, '2026-05-02 06:30:00');

        $this->actingAs($this->admin)
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '100.00',
                'method' => 'HDFC D',
                'reference' => 'UTR-ADV-1',
                'payment_date' => '2026-06-02',
                'return_to' => '/finance/customer-ledger',
                'allocations' => [
                    ['statutory_invoice_id' => $invoiceA->id, 'amount' => '20.00'],
                    ['statutory_invoice_id' => $invoiceB->id, 'amount' => '30.00'],
                ],
            ])
            ->assertRedirect('/finance/customer-ledger')
            ->assertSessionHas('status');

        $payment = CustomerPayment::query()->first();
        $this->assertNotNull($payment);
        $this->assertSame(50.00, $this->payments->unallocatedForPayment($payment));

        $ledger = app(CustomerLedgerService::class)->statement($customer, '2026-27', 'all');
        $this->assertSame(100.00, round((float) $ledger['received'], 2));
        $this->assertSame(50.00, round((float) $ledger['available_advance'], 2));
        $this->assertSame(-50.00, round((float) $ledger['closing'], 2));

        $page = $this->actingAs($this->admin)
            ->get(route('finance.customer-ledger.index', ['customer_id' => $customer->id, 'fy' => '2026-27']))
            ->assertOk();
        $page->assertSee('Available advance credit: ₹50.00', false);
        $page->assertSee('UTR-ADV-1', false);
    }

    public function test_apply_advance_uses_fifo_without_duplicate_customer_payment(): void
    {
        $customer = $this->customer('APPLY ADV');
        $invoiceA = $this->deskInvoice($customer, 'INV-APP-A', 20.00, '2026-05-01 06:30:00');
        $invoiceB = $this->deskInvoice($customer, 'INV-APP-B', 30.00, '2026-05-02 06:30:00');
        $invoiceC = $this->deskInvoice($customer, 'INV-APP-C', 60.00, '2026-05-03 06:30:00');

        $this->actingAs($this->admin)->post(route('finance.payments.lump-sum'), [
            'customer_id' => $customer->id,
            'amount' => '100.00',
            'method' => 'Cash',
            'reference' => 'UTR-APP-ADV',
            'payment_date' => '2026-06-01',
            'return_to' => '/finance/customer-ledger',
            'allocations' => [
                ['statutory_invoice_id' => $invoiceA->id, 'amount' => '20.00'],
                ['statutory_invoice_id' => $invoiceB->id, 'amount' => '30.00'],
            ],
        ])->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('finance.payments.apply-advance'), [
                'customer_id' => $customer->id,
                'statutory_invoice_id' => $invoiceC->id,
                'return_to' => '/finance/customer-ledger?customer_id='.$customer->id,
            ])
            ->assertRedirect('/finance/customer-ledger?customer_id='.$customer->id)
            ->assertSessionHas('status');

        $this->assertSame(1, CustomerPayment::query()->count());
        $this->assertSame(10.00, $this->payments->outstandingForInvoice($invoiceC->fresh()));
        $this->assertSame(0.0, $this->payments->availableAdvanceForCustomer($customer->id));
    }

    public function test_historical_pos_invoice_in_lump_sum_requires_backfill_permission(): void
    {
        $finance = $this->financeRecorder(backfill: true);
        $denied = $this->financeRecorder(backfill: false);
        $invoice = $this->historicalPosInvoice('HIST-LUMP-1');
        $customer = $invoice->inventorySale?->customer;
        $this->assertNotNull($customer);

        $this->actingAs($finance)
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '118.00',
                'method' => 'HDFC M',
                'reference' => 'UTR-HIST-LUMP',
                'payment_date' => '2026-09-16',
                'return_to' => '/finance/receivables',
                'allocations' => [
                    ['statutory_invoice_id' => $invoice->id, 'amount' => '118.00'],
                ],
            ])
            ->assertRedirect('/finance/receivables');

        $this->assertSame(1, CustomerPayment::query()->count());
        $this->assertSame(1, StatutoryInvoicePaymentReconciliation::query()->count());
        $record = StatutoryInvoicePaymentReconciliation::query()->first();
        $this->assertNotNull($record);
        $this->assertSame(StatutoryInvoicePaymentBackfillOutcome::Paid, $record->outcome);

        $invoiceTwo = $this->historicalPosInvoice('HIST-LUMP-2');
        $customerTwo = $invoiceTwo->inventorySale?->customer;
        $this->assertNotNull($customerTwo);

        $this->actingAs($denied)
            ->from('/finance/receivables')
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customerTwo->id,
                'amount' => '118.00',
                'method' => 'HDFC M',
                'reference' => 'UTR-HIST-DENY',
                'payment_date' => '2026-09-16',
                'return_to' => '/finance/receivables',
                'allocations' => [
                    ['statutory_invoice_id' => $invoiceTwo->id, 'amount' => '118.00'],
                ],
            ])
            ->assertRedirect('/finance/receivables')
            ->assertSessionHasErrors('allocations');
    }

    public function test_validation_rejects_over_allocation_duplicate_utr_and_over_invoice(): void
    {
        $customer = $this->customer('VALIDATION');
        $invoice = $this->deskInvoice($customer, 'INV-VAL-1', 25.00, '2026-05-01 06:30:00');

        $this->actingAs($this->admin)
            ->from('/finance/receivables')
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '20.00',
                'method' => 'Cash',
                'reference' => 'UTR-OVER-ALLOC',
                'payment_date' => '2026-06-01',
                'return_to' => '/finance/receivables',
                'allocations' => [
                    ['statutory_invoice_id' => $invoice->id, 'amount' => '25.00'],
                ],
            ])
            ->assertRedirect('/finance/receivables')
            ->assertSessionHasErrors('allocations');

        $this->actingAs($this->admin)
            ->from('/finance/receivables')
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '10.00',
                'method' => 'Cash',
                'reference' => 'UTR-SUM-EXCEED',
                'payment_date' => '2026-06-01',
                'return_to' => '/finance/receivables',
                'allocations' => [
                    ['statutory_invoice_id' => $invoice->id, 'amount' => '15.00'],
                ],
            ])
            ->assertRedirect('/finance/receivables')
            ->assertSessionHasErrors('allocations');

        $this->actingAs($this->admin)->post(route('finance.payments.lump-sum'), [
            'customer_id' => $customer->id,
            'amount' => '10.00',
            'method' => 'Cash',
            'reference' => 'UTR-DUP-1',
            'payment_date' => '2026-06-01',
            'return_to' => '/finance/receivables',
            'allocations' => [
                ['statutory_invoice_id' => $invoice->id, 'amount' => '10.00'],
            ],
        ])->assertRedirect();

        $this->actingAs($this->admin)
            ->from('/finance/receivables')
            ->post(route('finance.payments.lump-sum'), [
                'customer_id' => $customer->id,
                'amount' => '5.00',
                'method' => 'Cash',
                'reference' => 'UTR-DUP-1',
                'payment_date' => '2026-06-02',
                'return_to' => '/finance/receivables',
                'allocations' => [],
            ])
            ->assertRedirect('/finance/receivables')
            ->assertSessionHasErrors('reference');

        $this->assertSame(1, CustomerPayment::query()->where('reference', 'UTR-DUP-1')->count());
    }

    private function customer(string $name): InventoryCustomer
    {
        return InventoryCustomer::query()->create([
            'name' => $name,
            'phone' => '9813'.substr(md5($name), 0, 6),
            'gstin' => '07AAGCG1234A1Z5',
        ]);
    }

    private function deskInvoice(
        InventoryCustomer $customer,
        string $number,
        float $value,
        string $issuedAt,
    ): StatutoryInvoice {
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => $number,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::External,
            'source_id' => $number,
            'idempotency_key' => 'lump-'.$number,
            'buyer_name' => $customer->name,
            'buyer_phone' => $customer->phone,
            'buyer_gstin' => $customer->gstin,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'taxable_value' => $value,
            'tax_total' => 0,
            'invoice_value' => $value,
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

    private function historicalPosInvoice(string $marker): StatutoryInvoice
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'LUMP-'.$marker,
            'name' => 'Mantra Device '.$marker,
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInSerialized($product, $this->branch, ['SN-'.$marker], $this->admin);

        $sale = app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Historic Lump', 'phone' => '981400'.substr(preg_replace('/\D/', '', $marker), 0, 4)],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-'.$marker],
            ]],
            paymentMethod: 'Cash',
            actor: $this->admin,
            statutory: ['place_of_supply_state' => 'Delhi'],
        );

        $invoice = app(StatutoryInvoiceService::class)->issueFromPosSale($sale, $this->admin);
        DB::table('statutory_invoices')->where('id', $invoice->id)->update([
            'issued_at' => '2026-09-16 11:30:00',
        ]);

        return $invoice->fresh(['inventorySale.customer']) ?? $invoice;
    }

    private function financeRecorder(bool $backfill): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $permissions = [
            RolePermissionSeeder::PERMISSION_FINANCE_VIEW,
            RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_VIEW,
            RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_RECORD,
        ];
        if ($backfill) {
            $permissions[] = RolePermissionSeeder::PERMISSION_FINANCE_INVOICES_PAYMENT_BACKFILL;
        }
        $user->givePermissionTo($permissions);
        $this->assertSame($backfill, FinanceAccess::allowsPaymentBackfill($user));

        return $user;
    }
}
