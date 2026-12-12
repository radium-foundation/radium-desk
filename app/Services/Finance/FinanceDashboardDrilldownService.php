<?php

namespace App\Services\Finance;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookHandoverStatus;
use App\Enums\FinanceExpenseStatus;
use App\Enums\FinanceJournalSourceType;
use App\Models\CashBookEntry;
use App\Models\CashBookHandover;
use App\Models\CustomerPayment;
use App\Models\FinanceExpense;
use App\Models\FinanceJournalLine;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class FinanceDashboardDrilldownService
{
    public function __construct(
        private readonly GlCashOnHandBalanceService $glCash,
        private readonly FinanceDashboardKpiService $kpis,
    ) {}

    /**
     * @return array{
     *     title: string,
     *     total: string,
     *     total_amount: float,
     *     rows: list<array<string, mixed>>,
     *     reconciliation: array<string, mixed>,
     * }
     */
    public function cashDrawer(): array
    {
        $totalGl = $this->glCash->balance();
        $userIds = $this->cashDrawerUserIds();

        $rows = User::query()
            ->whereIn('id', $userIds)
            ->orderBy('name')
            ->get()
            ->map(fn (User $user): array => $this->cashDrawerRow($user))
            ->filter(fn (array $row): bool => $row['has_activity'])
            ->values()
            ->all();

        $sumPerson = round(collect($rows)->sum('net_cash_held'), 2);
        $openingNet = $this->gl1000NetForSources([FinanceJournalSourceType::OpeningBalance]);
        $posNet = $this->gl1000NetForSources([FinanceJournalSourceType::PosSale]);
        $reconciliationNet = round($totalGl - $sumPerson, 2);
        $residual = round($reconciliationNet - $openingNet - $posNet, 2);

        return [
            'title' => 'Cash Drawer Balance',
            'total' => $this->inr($totalGl),
            'total_amount' => $totalGl,
            'rows' => array_map(fn (array $row): array => $this->publicCashDrawerRow($row), $rows),
            'reconciliation' => [
                'person' => 'Opening Balance & POS Cash',
                'role' => null,
                'cash_in' => '—',
                'cash_out' => '—',
                'handovers' => '—',
                'net_cash_held' => $this->inr($reconciliationNet),
                'net_cash_held_amount' => $reconciliationNet,
                'opening_balance_amount' => $openingNet,
                'pos_sale_amount' => $posNet,
                'residual_adjustment_amount' => $residual,
                'is_reconciliation' => true,
                'entries_url' => null,
            ],
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     total: string,
     *     total_amount: float,
     *     empty_message: string|null,
     *     rows: list<array<string, mixed>>,
     * }
     */
    public function todayCollection(): array
    {
        $today = Carbon::now(FinanceDashboardKpiService::TIMEZONE)->toDateString();
        $total = $this->kpisCollectionTotal($today);

        $groups = [];

        $cashEntries = CashBookEntry::query()
            ->with('creator')
            ->where('status', CashBookEntryStatus::Posted->value)
            ->where('type', CashBookEntryType::Income->value)
            ->where('entry_date', '>=', $today)
            ->where('entry_date', '<', Carbon::parse($today, FinanceDashboardKpiService::TIMEZONE)->addDay()->toDateString())
            ->get();

        foreach ($cashEntries as $entry) {
            $personKey = $entry->created_by ?? 0;
            $mode = 'Cash';
            $groupKey = $personKey.'|'.$mode;
            $groups[$groupKey] = $groups[$groupKey] ?? $this->emptyCollectionGroup($personKey, $mode, $entry->creator);
            $groups[$groupKey]['count']++;
            $groups[$groupKey]['total_amount'] += (float) $entry->amount;
            $groups[$groupKey]['details'][] = [
                'label' => $entry->entry_no,
                'amount' => $this->inr((float) $entry->amount),
                'amount_raw' => (float) $entry->amount,
                'at' => $this->istTime($entry->created_at),
                'remark' => $entry->remark,
            ];
            $groups[$groupKey]['latest_at'] = $this->maxTime($groups[$groupKey]['latest_at'], $entry->created_at);
        }

        $payments = CustomerPayment::query()
            ->with('recorder')
            ->where('payment_date', '>=', $today)
            ->where('payment_date', '<', Carbon::parse($today, FinanceDashboardKpiService::TIMEZONE)->addDay()->toDateString())
            ->get();

        foreach ($payments as $payment) {
            $personKey = $payment->recorded_by ?? 0;
            $mode = $this->normalizePaymentMode($payment->method);
            $groupKey = $personKey.'|'.$mode;
            $groups[$groupKey] = $groups[$groupKey] ?? $this->emptyCollectionGroup($personKey, $mode, $payment->recorder);
            $groups[$groupKey]['count']++;
            $groups[$groupKey]['total_amount'] += (float) $payment->amount;
            $groups[$groupKey]['details'][] = [
                'label' => $payment->payment_number,
                'amount' => $this->inr((float) $payment->amount),
                'amount_raw' => (float) $payment->amount,
                'at' => $this->istTime($payment->created_at),
                'remark' => $payment->notes,
            ];
            $groups[$groupKey]['latest_at'] = $this->maxTime($groups[$groupKey]['latest_at'], $payment->created_at);
        }

        $rows = collect($groups)
            ->map(function (array $group): array {
                $group['total_amount'] = round($group['total_amount'], 2);
                $group['total'] = $this->inr($group['total_amount']);
                $group['latest_time'] = $group['latest_at'] !== null
                    ? $this->istTime($group['latest_at'])
                    : '—';

                return $group;
            })
            ->sortBy([
                ['person_name', 'asc'],
                ['mode', 'asc'],
            ])
            ->values()
            ->all();

        return [
            'title' => "Today's Collection",
            'total' => $this->inr($total),
            'total_amount' => $total,
            'empty_message' => $total === 0.0 ? 'No collections recorded yet today (IST)' : null,
            'rows' => $rows,
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     total: string,
     *     total_amount: float,
     *     empty_message: string|null,
     *     rows: list<array<string, mixed>>,
     * }
     */
    public function todayExpense(): array
    {
        $today = Carbon::now(FinanceDashboardKpiService::TIMEZONE)->toDateString();
        $total = $this->kpisExpenseTotal($today);
        $next = Carbon::parse($today, FinanceDashboardKpiService::TIMEZONE)->addDay()->toDateString();

        $byPerson = [];

        $cashBook = CashBookEntry::query()
            ->with('creator')
            ->where('status', CashBookEntryStatus::Posted->value)
            ->where('type', CashBookEntryType::Expense->value)
            ->where('entry_date', '>=', $today)
            ->where('entry_date', '<', $next)
            ->get();

        foreach ($cashBook as $entry) {
            $userId = $entry->created_by;
            $byPerson[$userId] = $byPerson[$userId] ?? $this->emptyExpensePersonRow($entry->creator, $userId);
            $byPerson[$userId]['cash_expenses'] += (float) $entry->amount;
            $byPerson[$userId]['count']++;
            if ($entry->receipt_path) {
                $byPerson[$userId]['receipts_attached']++;
            }
            $byPerson[$userId]['items'][] = $this->expenseItemFromCashBook($entry);
        }

        $finance = FinanceExpense::query()
            ->with(['creator', 'category'])
            ->where('status', FinanceExpenseStatus::Posted->value)
            ->where('expense_date', '>=', $today)
            ->where('expense_date', '<', $next)
            ->get();

        foreach ($finance as $expense) {
            $userId = $expense->created_by;
            $byPerson[$userId] = $byPerson[$userId] ?? $this->emptyExpensePersonRow($expense->creator, $userId);
            if ($expense->cash_account_id !== null) {
                $byPerson[$userId]['cash_expenses'] += (float) $expense->amount;
            } else {
                $byPerson[$userId]['bank_upi_expenses'] += (float) $expense->amount;
            }
            $byPerson[$userId]['count']++;
            if ($expense->receipt_path) {
                $byPerson[$userId]['receipts_attached']++;
            }
            $byPerson[$userId]['items'][] = $this->expenseItemFromFinance($expense);
        }

        $rows = collect($byPerson)
            ->map(function (array $row): array {
                $row['cash_expenses'] = round($row['cash_expenses'], 2);
                $row['bank_upi_expenses'] = round($row['bank_upi_expenses'], 2);
                $row['total_amount'] = round($row['cash_expenses'] + $row['bank_upi_expenses'], 2);
                $row['cash_expenses_fmt'] = $this->inr($row['cash_expenses']);
                $row['bank_upi_expenses_fmt'] = $this->inr($row['bank_upi_expenses']);
                $row['total'] = $this->inr($row['total_amount']);
                $missing = max(0, $row['count'] - $row['receipts_attached']);
                $row['receipts'] = $missing === 0
                    ? $row['receipts_attached'].'/'.$row['count']
                    : ($row['receipts_attached'].'/'.$row['count'].', '.$missing.' missing');

                return $row;
            })
            ->sortBy('person_name')
            ->values()
            ->all();

        return [
            'title' => "Today's Expense",
            'total' => $this->inr($total),
            'total_amount' => $total,
            'empty_message' => $total === 0.0 ? 'No expenses recorded yet today (IST)' : null,
            'rows' => $rows,
        ];
    }

    /** @return list<int> */
    private function cashDrawerUserIds(): array
    {
        $entryIds = CashBookEntry::query()
            ->where('status', CashBookEntryStatus::Posted->value)
            ->distinct()
            ->pluck('created_by');

        $cashExpenseIds = FinanceExpense::query()
            ->where('status', FinanceExpenseStatus::Posted->value)
            ->whereNotNull('cash_account_id')
            ->distinct()
            ->pluck('created_by');

        $fromIds = CashBookHandover::query()
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->pluck('from_user_id');
        $toIds = CashBookHandover::query()
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->pluck('to_user_id');

        return $entryIds
            ->merge($cashExpenseIds)
            ->merge($fromIds)
            ->merge($toIds)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     user_id: int,
     *     has_activity: bool,
     *     cash_in: float,
     *     cash_out: float,
     *     handovers: float,
     *     net_cash_held: float,
     *     user: User,
     * }
     */
    private function cashDrawerRow(User $user): array
    {
        $userId = $user->id;

        $cashIn = round((float) CashBookEntry::query()
            ->where('created_by', $userId)
            ->where('status', CashBookEntryStatus::Posted->value)
            ->where('type', CashBookEntryType::Income->value)
            ->sum('amount'), 2);

        $cashBookOut = round((float) CashBookEntry::query()
            ->where('created_by', $userId)
            ->where('status', CashBookEntryStatus::Posted->value)
            ->where('type', CashBookEntryType::Expense->value)
            ->sum('amount'), 2);

        $financeCashOut = round((float) FinanceExpense::query()
            ->where('created_by', $userId)
            ->where('status', FinanceExpenseStatus::Posted->value)
            ->whereNotNull('cash_account_id')
            ->sum('amount'), 2);

        $cashOut = round($cashBookOut + $financeCashOut, 2);

        $handedOut = round((float) CashBookHandover::query()
            ->where('from_user_id', $userId)
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->sum('amount'), 2);

        $handedIn = round((float) CashBookHandover::query()
            ->where('to_user_id', $userId)
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->sum('amount'), 2);

        $handovers = round($handedIn - $handedOut, 2);
        $net = round($cashIn - $cashOut + $handovers, 2);

        $hasActivity = $cashIn !== 0.0
            || $cashOut !== 0.0
            || $handedOut !== 0.0
            || $handedIn !== 0.0;

        return [
            'user_id' => $userId,
            'has_activity' => $hasActivity,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'handovers' => $handovers,
            'net_cash_held' => $net,
            'user' => $user,
        ];
    }

    /**
     * @param  array{
     *     user_id: int,
     *     cash_in: float,
     *     cash_out: float,
     *     handovers: float,
     *     net_cash_held: float,
     *     user: User,
     * }  $row
     * @return array<string, mixed>
     */
    private function publicCashDrawerRow(array $row): array
    {
        $user = $row['user'];
        $handoverFormatted = $row['handovers'] === 0.0
            ? '—'
            : (($row['handovers'] > 0 ? '+' : '').$this->inr(abs($row['handovers'])));

        return [
            'person' => $user->name,
            'role' => $this->roleLabel($user),
            'cash_in' => $this->inr($row['cash_in']),
            'cash_out' => $this->inr($row['cash_out']),
            'handovers' => $handoverFormatted,
            'net_cash_held' => $this->inr($row['net_cash_held']),
            'net_cash_held_amount' => $row['net_cash_held'],
            'is_reconciliation' => false,
            'entries_url' => route('cash-book.index', ['staff_id' => $user->id, 'period' => 'all']),
        ];
    }

    /**
     * @param  list<FinanceJournalSourceType>  $types
     */
    private function gl1000NetForSources(array $types): float
    {
        $accountId = $this->glCash->cashOnHandAccountId();
        if ($accountId === null) {
            return 0.0;
        }

        $typeValues = array_map(static fn (FinanceJournalSourceType $t): string => $t->value, $types);

        $totals = FinanceJournalLine::query()
            ->where('account_id', $accountId)
            ->whereHas('journal', fn (Builder $q) => $q->whereIn('source_type', $typeValues))
            ->selectRaw('COALESCE(SUM(debit), 0) as total_debit, COALESCE(SUM(credit), 0) as total_credit')
            ->first();

        $debit = (float) ($totals->total_debit ?? 0);
        $credit = (float) ($totals->total_credit ?? 0);

        return round($debit - $credit, 2);
    }

    private function kpisCollectionTotal(string $today): float
    {
        return $this->kpis->todaysCollectionTotal($today);
    }

    private function kpisExpenseTotal(string $today): float
    {
        return $this->kpis->todaysExpenseTotal($today);
    }

    private function normalizePaymentMode(?string $method): string
    {
        $normalized = strtoupper(trim((string) $method));

        if ($normalized === '' || $normalized === 'CASH') {
            return 'Cash';
        }

        if (str_contains($normalized, 'UPI')) {
            return 'UPI';
        }

        if (str_contains($normalized, 'POS')) {
            return 'POS';
        }

        return 'Bank';
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCollectionGroup(int $personKey, string $mode, ?User $user): array
    {
        return [
            'person_key' => $personKey,
            'person_name' => $personKey === 0
                ? 'System / Online'
                : ($user?->name ?? 'Unknown'),
            'role' => $personKey === 0 ? null : ($user !== null ? $this->roleLabel($user) : null),
            'mode' => $mode,
            'count' => 0,
            'total_amount' => 0.0,
            'latest_at' => null,
            'details' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyExpensePersonRow(?User $user, ?int $userId): array
    {
        return [
            'person_key' => $userId ?? 0,
            'person_name' => $user?->name ?? 'Unknown',
            'role' => $user !== null ? $this->roleLabel($user) : null,
            'cash_expenses' => 0.0,
            'bank_upi_expenses' => 0.0,
            'count' => 0,
            'receipts_attached' => 0,
            'items' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseItemFromCashBook(CashBookEntry $entry): array
    {
        $receiptUrl = ($entry->receipt_path && $entry->receipt_disk)
            ? route('cash-book.receipt', $entry)
            : null;

        return [
            'source' => 'cash_book',
            'reference' => $entry->entry_no,
            'category' => $entry->category,
            'remark' => $entry->remark,
            'amount' => $this->inr((float) $entry->amount),
            'amount_raw' => (float) $entry->amount,
            'approval_status' => 'Posted',
            'receipt_url' => $receiptUrl,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseItemFromFinance(FinanceExpense $expense): array
    {
        $receiptUrl = $expense->receipt_path
            ? Storage::disk('public')->url($expense->receipt_path)
            : null;

        return [
            'source' => 'finance_expense',
            'reference' => $expense->expense_no,
            'category' => $expense->category?->name ?? '—',
            'remark' => $expense->description,
            'amount' => $this->inr((float) $expense->amount),
            'amount_raw' => (float) $expense->amount,
            'approval_status' => 'Posted',
            'receipt_url' => $receiptUrl,
        ];
    }

    private function roleLabel(User $user): string
    {
        if ($user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return 'Super Admin';
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN)) {
            return 'Operations Admin';
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_ADMIN)) {
            return 'Admin';
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_AGENT)) {
            return 'Agent';
        }

        return 'Staff';
    }

    private function istTime(?Carbon $at): string
    {
        if ($at === null) {
            return '—';
        }

        return $at->copy()->timezone(FinanceDashboardKpiService::TIMEZONE)->format('g:i A');
    }

    private function maxTime(?Carbon $current, ?Carbon $candidate): ?Carbon
    {
        if ($candidate === null) {
            return $current;
        }

        if ($current === null || $candidate->greaterThan($current)) {
            return $candidate;
        }

        return $current;
    }

    private function inr(float $amount): string
    {
        return '₹'.number_format($amount, 2);
    }
}