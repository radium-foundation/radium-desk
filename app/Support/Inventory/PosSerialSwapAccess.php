<?php

namespace App\Support\Inventory;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

/**
 * Admin serial swap is role-gated on purpose.
 * Production deploys do not re-run RolePermissionSeeder, so a newly seeded
 * permission would stay off Avinash Admin until someone ran the seeder.
 * admin and superadmin already exist in production.
 */
final class PosSerialSwapAccess
{
    public static function allows(?User $user): bool
    {
        if (! PosAccess::allows($user) || $user === null) {
            return false;
        }

        return $user->hasRole(RolePermissionSeeder::ROLE_ADMIN)
            || $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN);
    }
}
