<?php

namespace App\Services\CashBook;

use App\Enums\CashBookHandoverStatus;
use App\Models\CashBookHandover;
use App\Models\User;
use App\Support\CashBook\CashBookAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashBookHandoverService
{
    public function __construct(
        private readonly CashBookPersonalSummaryService $personalSummary,
    ) {}

    /**
     * @param  array{to_user_id: int, amount: numeric, handover_date: string, remark?: string|null}  $data
     */
    public function initiate(User $from, array $data): CashBookHandover
    {
        $amount = round((float) $data['amount'], 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
        }

        $toUserId = (int) $data['to_user_id'];
        if ($toUserId === $from->id) {
            throw ValidationException::withMessages(['to_user_id' => 'Select a different recipient.']);
        }

        $to = User::query()->find($toUserId);
        if ($to === null || ! $to->is_active) {
            throw ValidationException::withMessages(['to_user_id' => 'Select a valid active staff member.']);
        }

        if (! CashBookAccess::canViewCompanyTotals($to)) {
            throw ValidationException::withMessages([
                'to_user_id' => 'Hand over cash to Ravi or Finance Lead only.',
            ]);
        }

        $held = $this->personalSummary->forUser($from)['my_cash_in_hand'];
        if ($amount > $held + 0.009) {
            throw ValidationException::withMessages([
                'amount' => 'Amount exceeds your cash in hand (₹'.number_format($held, 2).').',
            ]);
        }

        return CashBookHandover::query()->create([
            'from_user_id' => $from->id,
            'to_user_id' => $toUserId,
            'amount' => $amount,
            'handover_date' => Carbon::parse($data['handover_date'])->toDateString(),
            'remark' => isset($data['remark']) ? trim((string) $data['remark']) ?: null : null,
            'status' => CashBookHandoverStatus::Pending,
        ]);
    }

    public function confirm(CashBookHandover $handover, User $actor): CashBookHandover
    {
        if (! CashBookAccess::canViewCompanyTotals($actor)) {
            abort(403);
        }

        return DB::transaction(function () use ($handover, $actor): CashBookHandover {
            $locked = CashBookHandover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashBookHandoverStatus::Pending) {
                throw ValidationException::withMessages(['status' => 'This handover is no longer pending.']);
            }

            $locked->update([
                'status' => CashBookHandoverStatus::Confirmed,
                'confirmed_by' => $actor->id,
                'confirmed_at' => now(),
            ]);

            return $locked->fresh(['fromUser', 'toUser']);
        });
    }

    public function reject(CashBookHandover $handover, User $actor): CashBookHandover
    {
        if (! CashBookAccess::canViewCompanyTotals($actor)) {
            abort(403);
        }

        return DB::transaction(function () use ($handover, $actor): CashBookHandover {
            $locked = CashBookHandover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashBookHandoverStatus::Pending) {
                throw ValidationException::withMessages(['status' => 'This handover is no longer pending.']);
            }

            $locked->update([
                'status' => CashBookHandoverStatus::Rejected,
                'confirmed_by' => $actor->id,
                'confirmed_at' => now(),
            ]);

            return $locked->fresh(['fromUser', 'toUser']);
        });
    }
}