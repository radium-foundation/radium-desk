<?php

namespace App\Services\Finance;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\FinanceExpenseStatus;
use App\Enums\RefundStatus;
use App\Models\CashBookEntry;
use App\Models\CustomerPayment;
use App\Models\FinanceExpense;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Read-only finance dashboard totals.
 *
 * Cash drawer balance is GL 1000 · Cash on Hand. Today's expense includes
 * posted cash-book expenses and posted finance expenses for today (IST).
 */
class FinanceDashboardKpiService
{
    public const TIMEZONE = 'Asia/Kolkata';

    public function __construct(
        private readonly GlCashOnHandBalanceService $glCash,
    ) {}

    /**
     * @return list<array{key: string, label: string, value: string, hint: string}>
     */
    public function cards(): array
    {
        $today = Carbon::now(self::TIMEZONE)->toDateString();
        $balance = $this->glCash->balance();
        $collection = $this->todaysCollectionTotal($today);
        $expense = $this->todaysExpenseTotal($today);
        $refunds = $this->pendingRefunds();
        $drafts = $this->draftExpenseCount();

        return [
            [
                'key' => 'cash_book_balance',
                'label' => 'Cash Drawer Balance',
                'value' => $this->inr($balance),
                'hint' => 'Company cash on hand · View breakdown',
            ],
            [
                'key' => 'todays_collection',
                'label' => "Today's Collection",
                'value' => $this->inr($collection),
                'hint' => 'Today · IST',
            ],
            [
                'key' => 'todays_expense',
                'label' => "Today's Expense",
                'value' => $this->inr($expense),
                'hint' => 'Cash book + finance · today',
            ],
            [
                'key' => 'pending_refunds',
                'label' => 'Pending Refunds',
                'value' => $this->inr($refunds['amount']),
                'hint' => $refunds['count'].' open',
            ],
            [
                'key' => 'draft_expenses',
                'label' => 'Draft Expenses',
                'value' => (string) $drafts,
                'hint' => 'Pending approval',
            ],
        ];
    }

    public function todaysCollectionTotal(?string $today = null): float
    {
        $today ??= Carbon::now(self::TIMEZONE)->toDateString();

        return $this->todaysCollection($today);
    }

    public function todaysExpenseTotal(?string $today = null): float
    {
        $today ??= Carbon::now(self::TIMEZONE)->toDateString();

        return $this->todaysExpense($today);
    }

    private function todaysCollection(string $today): float
    {
        $cashBookIncome = (float) $this->onDate(CashBookEntry::query(), 'entry_date', $today)
            ->where('type', CashBookEntryType::Income->value)
            ->where('status', CashBookEntryStatus::Posted->value)
            ->sum('amount');

        $customerPayments = (float) $this->onDate(CustomerPayment::query(), 'payment_date', $today)
            ->sum('amount');

        return round($cashBookIncome + $customerPayments, 2);
    }

    private function todaysExpense(string $today): float
    {
        $cashBookExpense = (float) $this->onDate(CashBookEntry::query(), 'entry_date', $today)
            ->where('type', CashBookEntryType::Expense->value)
            ->where('status', CashBookEntryStatus::Posted->value)
            ->sum('amount');

        $financeExpense = (float) $this->onDate(FinanceExpense::query(), 'expense_date', $today)
            ->where('status', FinanceExpenseStatus::Posted->value)
            ->sum('amount');

        return round($cashBookExpense + $financeExpense, 2);
    }

    /**
     * Half-open day range so a DATE index stays usable and datetime-cast values still match.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function onDate($query, string $column, string $today)
    {
        $next = Carbon::parse($today, self::TIMEZONE)->addDay()->toDateString();

        return $query->where($column, '>=', $today)->where($column, '<', $next);
    }

    /**
     * @return array{count: int, amount: float}
     */
    private function pendingRefunds(): array
    {
        $row = RefundRequest::query()
            ->whereIn('status', [
                RefundStatus::Pending->value,
                RefundStatus::PendingExecution->value,
            ])
            ->selectRaw('COUNT(*) as open_count')
            ->selectRaw('COALESCE(SUM(COALESCE(refund_amount, amount, 0)), 0) as open_amount')
            ->first();

        return [
            'count' => (int) ($row->open_count ?? 0),
            'amount' => round((float) ($row->open_amount ?? 0), 2),
        ];
    }

    private function draftExpenseCount(): int
    {
        return FinanceExpense::query()
            ->where('status', FinanceExpenseStatus::Draft->value)
            ->count();
    }

    private function inr(float $amount): string
    {
        return '₹'.number_format($amount, 2);
    }
}