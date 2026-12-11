<?php

namespace App\Services\CashBook;

use App\Enums\CashBookEntryStatus;
use App\Models\CashBookEntry;
use App\Models\User;
use App\Support\CashBook\CashBookAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashBookApprovalService
{
    public function __construct(
        private readonly CashBookEntryService $entries,
    ) {}

    public function approve(CashBookEntry $entry, User $actor): CashBookEntry
    {
        if (! CashBookAccess::canViewCompanyTotals($actor)) {
            abort(403);
        }

        return DB::transaction(function () use ($entry, $actor): CashBookEntry {
            $locked = CashBookEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashBookEntryStatus::PendingApproval) {
                throw ValidationException::withMessages(['status' => 'Entry is not awaiting approval.']);
            }

            if ($locked->journal_id !== null) {
                throw ValidationException::withMessages(['status' => 'Entry already posted to the ledger.']);
            }

            $journal = $this->entries->postJournalForEntry($locked, $actor, 'cashbook:'.$locked->id.':approve');

            $locked->update([
                'status' => CashBookEntryStatus::Posted,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'journal_id' => $journal?->id,
            ]);

            return $locked->fresh(['creator', 'journal', 'approver']);
        });
    }

    public function reject(CashBookEntry $entry, User $actor, string $reason): CashBookEntry
    {
        if (! CashBookAccess::canViewCompanyTotals($actor)) {
            abort(403);
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['rejected_reason' => 'A reason is required.']);
        }

        return DB::transaction(function () use ($entry, $actor, $reason): CashBookEntry {
            $locked = CashBookEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashBookEntryStatus::PendingApproval) {
                throw ValidationException::withMessages(['status' => 'Entry is not awaiting approval.']);
            }

            $locked->update([
                'status' => CashBookEntryStatus::Rejected,
                'rejected_reason' => $reason,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            return $locked->fresh(['creator']);
        });
    }
}