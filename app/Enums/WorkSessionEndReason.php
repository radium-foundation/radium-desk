<?php

namespace App\Enums;

enum WorkSessionEndReason: string
{
    case ManualLogout = 'manual_logout';
    case AwayTimeout = 'away_timeout';
    case HumanInactivityStaff = 'human_inactivity_staff';
    case HumanInactivitySuperAdmin = 'human_inactivity_super_admin';
    case SessionReplaced = 'session_replaced';

    public function label(): string
    {
        return match ($this) {
            self::ManualLogout => 'Manual logout',
            self::AwayTimeout => 'Away timeout',
            self::HumanInactivityStaff => 'Staff inactivity timeout',
            self::HumanInactivitySuperAdmin => 'Super Admin inactivity timeout',
            self::SessionReplaced => 'Session replaced',
        };
    }

    public function isInactivityTimeout(): bool
    {
        return in_array($this, [
            self::AwayTimeout,
            self::HumanInactivityStaff,
            self::HumanInactivitySuperAdmin,
        ], true);
    }
}
