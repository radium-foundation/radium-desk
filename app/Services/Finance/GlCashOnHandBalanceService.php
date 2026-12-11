<?php

namespace App\Services\Finance;

use App\Models\FinanceAccount;
use Database\Seeders\FinanceChartOfAccountsSeeder;

/**
 * Company-wide physical cash — GL 1000 · Cash on Hand (SUM(debit) − SUM(credit)).
 */
class GlCashOnHandBalanceService
{
    public function __construct(
        private readonly AccountBalanceReadModel $balances,
    ) {}

    public function balance(): float
    {
        $account = FinanceAccount::query()
            ->where('code', FinanceChartOfAccountsSeeder::CODE_CASH_ON_HAND)
            ->where('is_active', true)
            ->first();

        if ($account === null) {
            return 0.0;
        }

        return $this->balances->balance((int) $account->id);
    }

    public function cashOnHandAccountId(): ?int
    {
        $account = FinanceAccount::query()
            ->where('code', FinanceChartOfAccountsSeeder::CODE_CASH_ON_HAND)
            ->where('is_active', true)
            ->value('id');

        return $account !== null ? (int) $account : null;
    }
}