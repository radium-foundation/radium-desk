<?php

namespace App\Enums;

enum HardwareReviewOutcome: string
{
    case ReviewTaken = 'review_taken';
    case Declined = 'declined';
    case Unreachable = 'unreachable';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ReviewTaken => '5★ Review Taken',
            self::Declined => 'Customer Declined',
            self::Unreachable => 'Unreachable',
            self::Other => 'Other',
        };
    }
}
