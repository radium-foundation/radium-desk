<?php

namespace App\Services\CashBook;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookHandoverStatus;
use App\Models\CashBookEntry;
use App\Models\CashBookHandover;
use App\Models\User;
use Illuminate\Support\Carbon;

class CashBookPersonalSummaryService
{
    /**
     * @return array{
     *     my_cash_in: float,
     *     my_expenses: float,
     *     my_cash_in_hand: float,
     *     todays_income: float,
     *     todays_expense: float
     * }
     */
    public function forUser(User $user, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->toDateString();
        $userId = $user->id;

        $posted = CashBookEntry::query()
            ->where('created_by', $userId)
            ->where('status', CashBookEntryStatus::Posted->value)
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $todayPosted = CashBookEntry::query()
            ->where('created_by', $userId)
            ->where('status', CashBookEntryStatus::Posted->value)
            ->whereDate('entry_date', $today)
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $cashIn = round((float) ($posted[CashBookEntryType::Income->value] ?? 0), 2);
        $cashOut = round((float) ($posted[CashBookEntryType::Expense->value] ?? 0), 2);

        $handedOut = round((float) CashBookHandover::query()
            ->where('from_user_id', $userId)
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->sum('amount'), 2);

        $handedIn = round((float) CashBookHandover::query()
            ->where('to_user_id', $userId)
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->sum('amount'), 2);

        $inHand = round($cashIn - $cashOut - $handedOut + $handedIn, 2);

        return [
            'my_cash_in' => $cashIn,
            'my_expenses' => $cashOut,
            'my_cash_in_hand' => $inHand,
            'todays_income' => round((float) ($todayPosted[CashBookEntryType::Income->value] ?? 0), 2),
            'todays_expense' => round((float) ($todayPosted[CashBookEntryType::Expense->value] ?? 0), 2),
        ];
    }
}