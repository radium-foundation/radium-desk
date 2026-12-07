<?php

namespace App\Support\Workforce;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

/**
 * Who may flip Auto Leave (non-login) back to Present.
 *
 * Super Admin, the designated leave approver (Shipra), and workforce
 * attendance approvers (short-attendance review). Regular agents cannot.
 */
final class AutoLeaveOverrideAccess
{
    public static function allows(?User $user): bool
    {
        if ($user === null || ! AttendanceManagementAccess::allows($user)) {
            return false;
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return true;
        }

        if ($user->can(RolePermissionSeeder::PERMISSION_SHORT_ATTENDANCE_REVIEW)) {
            return true;
        }

        $approver = strtolower(trim((string) config('workforce.leave_approver.email', '')));

        return $approver !== '' && strtolower((string) $user->email) === $approver;
    }
}
