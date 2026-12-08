<?php

namespace App\Support\HardwareFulfilment;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

/**
 * Receive Return / Release Serial is admin-gated on purpose.
 * Hardware operators and agents can view fulfilment, but only Admin and
 * Super Admin may restock or write off a sold serial.
 */
final class HardwareReturnSerialReleaseAccess
{
    public static function allows(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole(RolePermissionSeeder::ROLE_ADMIN)
            || $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN);
    }
}
