<?php

namespace App\Services\CashBook;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookHandoverStatus;
use App\Models\CashBookEntry;
use App\Models\CashBookHandover;
use App\Services\Finance\FinanceDashboardKpiService;
use App\Services\Finance\GlCashOnHandBalanceService;
use Illuminate\Support\Carbon;

/**
 * Cash book KPIs. Company available cash is GL 1000 · Cash on Hand.
 */
class CashBookSummaryService
{
    public function __construct(
        private readonly GlCashOnHandBalanceService $glCash,
    ) {}

    /**
     * @return array{
     *     todays_income: float,
     *     todays_expense: float,
     *     all_income: float,
     *     all_expense: float,
     *     cash_handed_over: float,
     *     cash_received_back: float,
     *     available_cash: float
     * }
     */
    public function dashboard(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::now(FinanceDashboardKpiService::TIMEZONE))->toDateString();

        $totals = CashBookEntry::query()
            ->where('status', CashBookEntryStatus::Posted->value)
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $todayTotals = CashBookEntry::query()
            ->where('status', CashBookEntryStatus::Posted->value)
            ->whereDate('entry_date', $today)
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $allIncome = round((float) ($totals[CashBookEntryType::Income->value] ?? 0), 2);
        $allExpense = round((float) ($totals[CashBookEntryType::Expense->value] ?? 0), 2);
        $todaysIncome = round((float) ($todayTotals[CashBookEntryType::Income->value] ?? 0), 2);
        $todaysExpense = round((float) ($todayTotals[CashBookEntryType::Expense->value] ?? 0), 2);

        $cashHandedOver = round((float) CashBookHandover::query()
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->sum('amount'), 2);

        $cashReceivedBack = 0.0;

        $availableCash = $this->glCash->balance();

        return [
            'todays_income' => $todaysIncome,
            'todays_expense' => $todaysExpense,
            'all_income' => $allIncome,
            'all_expense' => $allExpense,
            'cash_handed_over' => $cashHandedOver,
            'cash_received_back' => $cashReceivedBack,
            'available_cash' => $availableCash,
        ];
    }
}