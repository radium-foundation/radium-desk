<?php

namespace Tests\Feature\Finance;

use App\Enums\CashBookEntryType;
use App\Enums\CashBookExpenseCategory;
use App\Enums\CashBookIncomeSource;
use App\Enums\FinanceExpenseStatus;
use App\Enums\RefundStatus;
use App\Models\CashBookEntry;
use App\Models\CustomerPayment;
use App\Models\FinanceExpense;
use App\Models\FinanceExpenseCategory;
use App\Models\FinancePaymentMethod;
use App\Models\InventoryCustomer;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Finance\FinanceDashboardKpiService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinanceDashboardLiveKpiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
    }

    public function test_dashboard_renders_live_kpis_without_placeholder_copy(): void
    {
        $today = Carbon::now(FinanceDashboardKpiService::TIMEZONE)->toDateString();
        $yesterday = Carbon::now(FinanceDashboardKpiService::TIMEZONE)->subDay()->toDateString();

        $this->cashBook(CashBookEntryType::Income, '1000.00', $today, CashBookIncomeSource::CashSale->value);
        $this->cashBook(CashBookEntryType::Income, '400.00', $yesterday, CashBookIncomeSource::Accessories->value);
        $this->cashBook(CashBookEntryType::Expense, '100.00', $today, CashBookExpenseCategory::Tea->value);
        $removed = $this->cashBook(CashBookEntryType::Income, '999.00', $today, CashBookIncomeSource::Other->value);
        $removed->delete();

        $customer = InventoryCustomer::query()->create([
            'name' => 'Walk-in',
            'phone' => '9000000099',
        ]);
        CustomerPayment::query()->create([
            'payment_number' => 'PAY-TODAY',
            'customer_id' => $customer->id,
            'amount' => '250.50',
            'method' => 'UPI',
            'payment_date' => $today,
            'recorded_by' => $this->admin->id,
        ]);
        CustomerPayment::query()->create([
            'payment_number' => 'PAY-YESTERDAY',
            'customer_id' => $customer->id,
            'amount' => '80.00',
            'method' => 'Cash',
            'payment_date' => $yesterday,
            'recorded_by' => $this->admin->id,
        ]);

        $category = FinanceExpenseCategory::query()->where('name', 'Office')->firstOrFail();
        $method = FinancePaymentMethod::query()->where('name', 'Cash')->firstOrFail();
        $this->expense('75.25', $today, FinanceExpenseStatus::Posted, $category->id, $method->id);
        $this->expense('10.00', $today, FinanceExpenseStatus::Draft, $category->id, $method->id);
        $this->expense('20.00', $yesterday, FinanceExpenseStatus::Draft, $category->id, $method->id);

        $order = Order::factory()->create();
        RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'REF-OPEN-1',
            'amount' => 1500,
            'refund_amount' => 1500,
            'reason' => 'Open approval',
            'status' => RefundStatus::Pending,
            'requested_by' => $this->admin->id,
        ]);
        RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'REF-OPEN-2',
            'amount' => 200,
            'reason' => 'Awaiting execution',
            'status' => RefundStatus::PendingExecution,
            'requested_by' => $this->admin->id,
        ]);
        RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'REF-DONE',
            'amount' => 999,
            'refund_amount' => 999,
            'reason' => 'Already paid',
            'status' => RefundStatus::Completed,
            'requested_by' => $this->admin->id,
        ]);
        $deletedRefund = RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'REF-DELETED',
            'amount' => 50,
            'refund_amount' => 50,
            'reason' => 'Removed',
            'status' => RefundStatus::Pending,
            'requested_by' => $this->admin->id,
        ]);
        $deletedRefund->delete();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $html = $this->actingAs($this->admin)
            ->get(route('finance.dashboard'))
            ->assertOk()
            ->assertSee('Cash Book Balance')
            ->assertSee('Today\'s Collection')
            ->assertSee('Today\'s Expense')
            ->assertSee('Pending Refunds')
            ->assertSee('Draft Expenses')
            ->assertSee('₹1,300.00', false)
            ->assertSee('₹1,250.50', false)
            ->assertSee('₹85.25', false)
            ->assertSee('₹1,700.00', false)
            ->assertSee('2 open')
            ->assertSee('+ Record Expense')
            ->assertSee(route('finance.expenses.create'), false)
            ->assertSee(route('cash-book.index'), false)
            ->assertDontSee('Values are placeholders until ledger posting ships')
            ->assertDontSee('Finance dashboard widgets are static placeholders')
            ->assertDontSee('Cash in Hand')
            ->assertDontSee('Bank Balance')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/data-finance-kpi="draft_expenses"[\s\S]*?>\s*2\s*</',
            $html,
        );

        $kpiSql = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql): bool => $this->isKpiQuery($sql))
            ->values();

        $this->assertLessThanOrEqual(6, $kpiSql->count(), $kpiSql->implode("\n"));
        $kpiSql->each(function (string $sql): void {
            $this->assertMatchesRegularExpression('/\b(sum|count)\s*\(/i', $sql);
            $this->assertDoesNotMatchRegularExpression('/\bdate\s*\(/i', $sql);
            $this->assertStringNotContainsString('select *', strtolower($sql));
        });
    }

    private function isKpiQuery(string $sql): bool
    {
        $normalized = strtolower($sql);

        return str_contains($normalized, 'cash_book_entries')
            || str_contains($normalized, 'customer_payments')
            || str_contains($normalized, 'finance_expenses')
            || str_contains($normalized, 'refund_requests');
    }

    private function cashBook(CashBookEntryType $type, string $amount, string $date, string $category): CashBookEntry
    {
        return CashBookEntry::query()->create([
            'entry_no' => 'CB-'.str_replace('.', '', uniqid('', true)),
            'type' => $type,
            'amount' => $amount,
            'category' => $category,
            'remark' => 'Dashboard fixture',
            'entry_date' => $date,
            'created_by' => $this->admin->id,
        ]);
    }

    private function expense(
        string $amount,
        string $date,
        FinanceExpenseStatus $status,
        int $categoryId,
        int $methodId,
    ): void {
        FinanceExpense::query()->create([
            'expense_no' => 'EXP-'.str_replace('.', '', uniqid('', true)),
            'expense_date' => $date,
            'expense_category_id' => $categoryId,
            'amount' => $amount,
            'payment_method_id' => $methodId,
            'description' => 'Dashboard fixture',
            'status' => $status,
            'created_by' => $this->admin->id,
        ]);
    }
}
