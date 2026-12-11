<?php

namespace App\Enums;

enum CashBookEntryStatus: string
{
    case Posted = 'posted';
    case PendingApproval = 'pending_approval';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Posted => 'Posted',
            self::PendingApproval => 'Pending approval',
            self::Rejected => 'Rejected',
        };
    }
}