<?php

namespace App\Services\CashBook;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookHandoverStatus;
use App\Models\CashBookEntry;
use App\Models\CashBookHandover;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Per-staff physical cash held (posted entries ± confirmed handovers).
 */
class CashBookHolderStripService
{
    public function __construct(
        private readonly CashBookPersonalSummaryService $personalSummary,
    ) {}

    /**
     * @return Collection<int, array{user: User, cash_in_hand: float}>
     */
    public function holders(): Collection
    {
        $entryUserIds = CashBookEntry::query()
            ->where('status', CashBookEntryStatus::Posted->value)
            ->distinct()
            ->pluck('created_by');

        $fromIds = CashBookHandover::query()
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->pluck('from_user_id');
        $toIds = CashBookHandover::query()
            ->where('status', CashBookHandoverStatus::Confirmed)
            ->pluck('to_user_id');

        $ids = $entryUserIds->merge($fromIds)->merge($toIds)->unique()->filter();

        return User::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get()
            ->map(function (User $user): array {
                $summary = $this->personalSummary->forUser($user);

                return [
                    'user' => $user,
                    'cash_in_hand' => $summary['my_cash_in_hand'],
                ];
            })
            ->filter(fn (array $row): bool => $row['cash_in_hand'] !== 0.0 || CashBookEntry::query()
                ->where('created_by', $row['user']->id)
                ->where('status', CashBookEntryStatus::Posted->value)
                ->exists())
            ->values();
    }

    /**
     * Quick sanity: sum of per-person in-hand should not change company GL 1000.
     */
    public function totalHeldByStaff(): float
    {
        return round($this->holders()->sum('cash_in_hand'), 2);
    }
}