<?php

namespace App\Support\Inventory;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

final class PosAccess
{
    public static function allows(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->can(RolePermissionSeeder::PERMISSION_POS_VIEW);
    }

    public static function allowsPermission(?User $user, string $permission): bool
    {
        if (! self::allows($user)) {
            return false;
        }

        if ($permission === RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY
            && $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return true;
        }

        return $user->can($permission);
    }
}
