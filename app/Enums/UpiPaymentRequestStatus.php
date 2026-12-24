<?php

namespace App\Enums;

enum UpiPaymentRequestStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Verified => 'Verified',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::Pending => 'bg-warning text-dark',
            self::Verified => 'bg-success',
            self::Expired => 'bg-secondary',
            self::Cancelled => 'bg-light text-dark border',
        };
    }
}
