<?php

namespace App\Services\CashBook;

use App\Models\CashDailyClosing;
use App\Models\User;
use App\Services\Finance\GlCashOnHandBalanceService;
use Illuminate\Support\Carbon;

class CashDailyClosingService
{
    public function __construct(
        private readonly GlCashOnHandBalanceService $glCash,
    ) {}

    public function expectedCash(): float
    {
        return $this->glCash->balance();
    }

    /**
     * @param  array{closing_date: string, actual_cash: numeric, notes?: string|null}  $data
     */
    public function record(User $actor, array $data): CashDailyClosing
    {
        $date = Carbon::parse($data['closing_date'])->toDateString();
        $expected = $this->expectedCash();
        $actual = round((float) $data['actual_cash'], 2);
        $variance = round($actual - $expected, 2);

        return CashDailyClosing::query()->updateOrCreate(
            ['closing_date' => $date],
            [
                'expected_cash' => $expected,
                'actual_cash' => $actual,
                'variance' => $variance,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : null,
                'closed_by' => $actor->id,
                'closed_at' => now(),
            ],
        );
    }
}