<?php

namespace App\Support\HardwareFulfilment;

use App\Models\User;

/**
 * Post-RTO hardware closure actions follow the standard hardware fulfilment operate permission.
 */
final class HardwarePostRtoActionAccess
{
    public static function allows(?User $user): bool
    {
        return HardwareFulfilmentAccess::allows($user);
    }
}