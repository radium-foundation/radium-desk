<?php

namespace App\Support\CashBook;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class CashBookAccess
{
    /**
     * Company-wide cash totals (GL 1000, all-staff cash book, finance dashboard).
     * Super Admin, Finance Lead (Operations Admin + finance tabs), or explicit allow-list.
     */
    public static function canViewCompanyTotals(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return true;
        }

        $allowIds = config('finance.company_totals_user_ids', []);
        if (in_array($user->id, $allowIds, true)) {
            return true;
        }

        $email = strtolower(trim((string) $user->email));
        $allowEmails = config('finance.company_totals_emails', []);
        if ($email !== '' && in_array($email, $allowEmails, true)) {
            return true;
        }

        if ($user->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN)
            && $user->can(RolePermissionSeeder::PERMISSION_FINANCE_DASHBOARD_VIEW)
            && $user->can(RolePermissionSeeder::PERMISSION_FINANCE_CLOSINGS_VIEW)) {
            return true;
        }

        return false;
    }

    public static function assertCompanyTotals(?User $user): void
    {
        abort_unless(self::canViewCompanyTotals($user), 403);
    }

    public static function allowsView(?User $user): bool
    {
        return $user !== null && $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_VIEW);
    }

    public static function allowsCreate(?User $user): bool
    {
        return $user !== null
            && $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_VIEW)
            && $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_CREATE);
    }

    public static function allowsManage(?User $user): bool
    {
        return $user !== null
            && $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_VIEW)
            && $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_MANAGE);
    }

    public static function allowsBackdate(?User $user): bool
    {
        return $user !== null
            && $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN);
    }

    public static function allowsHistoricalImport(?User $user): bool
    {
        return $user !== null
            && $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)
            && $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_HISTORICAL);
    }

    /**
     * @throws ValidationException
     */
    public static function assertEntryDateAllowed(User $user, string $entryDate, ?string $backdateReason = null): void
    {
        try {
            $date = Carbon::parse($entryDate)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'entry_date' => 'Enter a valid date.',
            ]);
        }

        $today = now()->startOfDay();

        if ($date->greaterThan($today)) {
            throw ValidationException::withMessages([
                'entry_date' => 'Future dates are not allowed.',
            ]);
        }

        if ($date->equalTo($today)) {
            return;
        }

        // Back-dated.
        if (! self::allowsBackdate($user)) {
            throw ValidationException::withMessages([
                'entry_date' => 'Only Super Admin may back-date Cash Book entries.',
            ]);
        }

        $reason = trim((string) $backdateReason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'backdate_reason' => 'A reason is required for back-dated entries (e.g. Late entry, Forgot yesterday).',
            ]);
        }
    }
}
