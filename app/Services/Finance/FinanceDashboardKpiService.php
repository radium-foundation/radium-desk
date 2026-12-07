<?php

namespace App\Services\Finance;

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
 * Cash book balance is the net of cash-book income and expense.
 * Today's collection is today's IST cash-book income plus finance customer
 * payments dated today. Those books are recorded separately.
 * Today's expense is finance expenses dated today.
 * Pending refunds are open approval and execution rows.
 * Draft expenses are unposted expense records.
 */
class FinanceDashboardKpiService
{
    public const TIMEZONE = 'Asia/Kolkata';

    /**
     * @return list<array{key: string, label: string, value: string, hint: string}>
     */
    public function cards(): array
    {
        $today = Carbon::now(self::TIMEZONE)->toDateString();
        $balance = $this->cashBookBalance();
        $collection = $this->todaysCollection($today);
        $expense = $this->todaysExpense($today);
        $refunds = $this->pendingRefunds();
        $drafts = $this->draftExpenseCount();

        return [
            [
                'key' => 'cash_book_balance',
                'label' => 'Cash Book Balance',
                'value' => $this->inr($balance),
                'hint' => 'Net cash book',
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
                'hint' => 'Recorded expenses · today',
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

    private function cashBookBalance(): float
    {
        $totals = CashBookEntry::query()
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $income = (float) ($totals[CashBookEntryType::Income->value] ?? 0);
        $expense = (float) ($totals[CashBookEntryType::Expense->value] ?? 0);

        return round($income - $expense, 2);
    }

    private function todaysCollection(string $today): float
    {
        $cashBookIncome = (float) $this->onDate(CashBookEntry::query(), 'entry_date', $today)
            ->where('type', CashBookEntryType::Income->value)
            ->sum('amount');

        $customerPayments = (float) $this->onDate(CustomerPayment::query(), 'payment_date', $today)
            ->sum('amount');

        return round($cashBookIncome + $customerPayments, 2);
    }

    private function todaysExpense(string $today): float
    {
        return round((float) $this->onDate(FinanceExpense::query(), 'expense_date', $today)
            ->sum('amount'), 2);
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
