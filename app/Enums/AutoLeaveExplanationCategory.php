<?php

namespace App\Enums;

enum AutoLeaveExplanationCategory: string
{
    case Medical = 'medical';
    case FamilyEmergency = 'family_emergency';
    case Personal = 'personal';
    case ForgotToApply = 'forgot_to_apply';
    case TechnicalIssue = 'technical_issue';

    public function label(): string
    {
        return match ($this) {
            self::Medical => 'Medical',
            self::FamilyEmergency => 'Family Emergency',
            self::Personal => 'Personal',
            self::ForgotToApply => 'Forgot to Apply',
            self::TechnicalIssue => 'Technical Issue',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $category): string => $category->value, self::cases());
    }
}
