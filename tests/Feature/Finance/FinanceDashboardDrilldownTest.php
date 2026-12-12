<?php

namespace Tests\Feature\Finance;

use App\Enums\CashBookEntryType;
use App\Enums\CashBookExpenseCategory;
use App\Enums\CashBookHandoverStatus;
use App\Enums\CashBookIncomeSource;
use App\Enums\FinanceExpenseStatus;
use App\Enums\FinanceJournalSourceType;
use App\Models\CashBookEntry;
use App\Models\CashBookHandover;
use App\Models\CustomerPayment;
use App\Models\FinanceAccount;
use App\Models\FinanceExpense;
use App\Models\FinanceExpenseCategory;
use App\Models\FinanceJournal;
use App\Models\FinanceJournalLine;
use App\Models\FinancePaymentMethod;
use App\Models\InventoryCustomer;
use App\Models\User;
use App\Services\Finance\FinanceDashboardKpiService;
use App\Services\Finance\GlCashOnHandBalanceService;
use Database\Seeders\FinanceChartOfAccountsSeeder;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class FinanceDashboardDrilldownTest extends TestCase
{
    use RefreshDatabase;

    private User $ravi;

    private User $shipra;

    private User $admin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        $this->ravi = User::factory()->create(['is_active' => true, 'email' => 'ravi@example.com']);
        $this->ravi->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->shipra = User::factory()->create(['is_active' => true, 'email' => 'shipra@radiumbox.com']);
        $this->shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        $this->admin = User::factory()->create(['is_active' => true, 'email' => 'other-admin@example.com']);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->agent = User::factory()->create(['is_active' => true, 'email' => 'agent@example.com']);
        $this->agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
    }

    public function test_ravi_and_shipra_can_access_all_drilldown_endpoints(): void
    {
        foreach ([$this->ravi, $this->shipra] as $user) {
            $this->actingAs($user)->getJson(route('finance.dashboard.drilldown.cash-drawer'))->assertOk();
            $this->actingAs($user)->getJson(route('finance.dashboard.drilldown.today-collection'))->assertOk();
            $this->actingAs($user)->getJson(route('finance.dashboard.drilldown.today-expense'))->assertOk();
        }
    }

    public function test_non_allowlisted_admin_and_agent_get_forbidden_on_drilldowns(): void
    {
        foreach ([$this->admin, $this->agent] as $user) {
            $this->actingAs($user)->getJson(route('finance.dashboard.drilldown.cash-drawer'))->assertForbidden();
            $this->actingAs($user)->getJson(route('finance.dashboard.drilldown.today-collection'))->assertForbidden();
            $this->actingAs($user)->getJson(route('finance.dashboard.drilldown.today-expense'))->assertForbidden();
        }
    }

    public function test_dashboard_shows_owner_facing_cash_drawer_hint(): void
    {
        $this->seedGlCashBalance('500.00');

        $this->actingAs($this->ravi)
            ->get(route('finance.dashboard'))
            ->assertOk()
            ->assertSee('Company cash on hand · View breakdown', false)
            ->assertDontSee('GL 1000 · Cash on Hand', false);
    }

    public function test_cash_drawer_drilldown_reconciles_to_gl_balance(): void
    {
        $this->seedGlCashBalance('1000.00');
        $this->seedGlJournalNet(FinanceJournalSourceType::PosSale, '200.00');

        CashBookEntry::query()->create([
            'entry_no' => 'CB-IN-1',
            'type' => CashBookEntryType::Income,
            'amount' => '150.00',
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Counter',
            'entry_date' => now()->toDateString(),
            'created_by' => $this->agent->id,
            'status' => 'posted',
        ]);

        CashBookEntry::query()->create([
            'entry_no' => 'CB-OUT-1',
            'type' => CashBookEntryType::Expense,
            'amount' => '30.00',
            'category' => CashBookExpenseCategory::Tea->value,
            'remark' => 'Tea',
            'entry_date' => now()->toDateString(),
            'created_by' => $this->agent->id,
            'status' => 'posted',
        ]);

        CashBookHandover::query()->create([
            'from_user_id' => $this->agent->id,
            'to_user_id' => $this->ravi->id,
            'amount' => '20.00',
            'handover_date' => now()->toDateString(),
            'status' => CashBookHandoverStatus::Confirmed,
            'confirmed_by' => $this->ravi->id,
            'confirmed_at' => now(),
        ]);

        $gl = app(GlCashOnHandBalanceService::class)->balance();

        $payload = $this->actingAs($this->ravi)
            ->getJson(route('finance.dashboard.drilldown.cash-drawer'))
            ->assertOk()
            ->json();

        $personSum = collect($payload['rows'])->sum('net_cash_held_amount');
        $recon = (float) $payload['reconciliation']['net_cash_held_amount'];
        $this->assertEqualsWithDelta($gl, round($personSum + $recon, 2), 0.001);
        $this->assertEqualsWithDelta($gl, (float) $payload['total_amount'], 0.001);
    }

    public function test_today_collection_and_expense_drilldowns_match_kpi_service(): void
    {
        $today = Carbon::now(FinanceDashboardKpiService::TIMEZONE)->toDateString();
        $kpis = app(FinanceDashboardKpiService::class);

        CashBookEntry::query()->create([
            'entry_no' => 'CB-COL',
            'type' => CashBookEntryType::Income,
            'amount' => '100.00',
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Today income',
            'entry_date' => $today,
            'created_by' => $this->ravi->id,
            'status' => 'posted',
        ]);

        $customer = InventoryCustomer::query()->create(['name' => 'Buyer', 'phone' => '9000000001']);
        CustomerPayment::query()->create([
            'payment_number' => 'PAY-IST',
            'customer_id' => $customer->id,
            'amount' => '250.50',
            'method' => 'UPI',
            'payment_date' => $today,
            'recorded_by' => $this->ravi->id,
        ]);

        CashBookEntry::query()->create([
            'entry_no' => 'CB-EXP',
            'type' => CashBookEntryType::Expense,
            'amount' => '40.00',
            'category' => CashBookExpenseCategory::Tea->value,
            'remark' => 'Snack',
            'entry_date' => $today,
            'created_by' => $this->ravi->id,
            'status' => 'posted',
        ]);

        $category = FinanceExpenseCategory::query()->where('name', 'Office')->firstOrFail();
        $method = FinancePaymentMethod::query()->where('name', 'Cash')->firstOrFail();
        FinanceExpense::query()->create([
            'expense_no' => 'EXP-IST',
            'expense_date' => $today,
            'expense_category_id' => $category->id,
            'amount' => '35.25',
            'payment_method_id' => $method->id,
            'description' => 'Courier',
            'status' => FinanceExpenseStatus::Posted,
            'created_by' => $this->ravi->id,
        ]);

        $expectedCollection = $kpis->todaysCollectionTotal($today);
        $expectedExpense = $kpis->todaysExpenseTotal($today);

        $collection = $this->actingAs($this->ravi)
            ->getJson(route('finance.dashboard.drilldown.today-collection'))
            ->assertOk()
            ->json();

        $expense = $this->actingAs($this->ravi)
            ->getJson(route('finance.dashboard.drilldown.today-expense'))
            ->assertOk()
            ->json();

        $this->assertSame($expectedCollection, $collection['total_amount']);
        $this->assertSame(
            $expectedCollection,
            round(collect($collection['rows'])->sum('total_amount'), 2),
        );

        $this->assertSame($expectedExpense, $expense['total_amount']);
        $this->assertSame(
            $expectedExpense,
            round(collect($expense['rows'])->sum('total_amount'), 2),
        );
    }

    private function seedGlCashBalance(string $netDebit): void
    {
        $account = FinanceAccount::query()
            ->where('code', FinanceChartOfAccountsSeeder::CODE_CASH_ON_HAND)
            ->firstOrFail();

        $journal = FinanceJournal::query()->create([
            'journal_no' => 'TEST-DRILL-'.uniqid(),
            'source_type' => FinanceJournalSourceType::OpeningBalance,
            'source_id' => 1,
            'idempotency_key' => 'test:drill:opening:'.uniqid(),
            'memo' => 'Fixture',
            'entry_date' => now()->toDateString(),
            'posted_by' => $this->ravi->id,
            'posted_at' => now(),
        ]);

        FinanceJournalLine::query()->create([
            'journal_id' => $journal->id,
            'account_id' => $account->id,
            'line_no' => 1,
            'debit' => $netDebit,
            'credit' => '0.00',
            'description' => 'Fixture',
        ]);

        Cache::flush();
    }

    private function seedGlJournalNet(FinanceJournalSourceType $sourceType, string $netDebit): void
    {
        $account = FinanceAccount::query()
            ->where('code', FinanceChartOfAccountsSeeder::CODE_CASH_ON_HAND)
            ->firstOrFail();

        $journal = FinanceJournal::query()->create([
            'journal_no' => 'TEST-DRILL-'.uniqid(),
            'source_type' => $sourceType,
            'source_id' => random_int(1000, 9999),
            'idempotency_key' => 'test:drill:'.$sourceType->value.':'.uniqid(),
            'memo' => 'Fixture',
            'entry_date' => now()->toDateString(),
            'posted_by' => $this->ravi->id,
            'posted_at' => now(),
        ]);

        FinanceJournalLine::query()->create([
            'journal_id' => $journal->id,
            'account_id' => $account->id,
            'line_no' => 1,
            'debit' => $netDebit,
            'credit' => '0.00',
            'description' => 'Fixture',
        ]);

        Cache::flush();
    }
}