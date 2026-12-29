<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use App\Services\AlreadyWhitelistedUnlockService;
use Database\Seeders\RolePermissionSeeder;

class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('orders.view');
    }

    public function view(User $user, Order $order): bool
    {
        return $user->can('orders.view');
    }

    public function create(User $user): bool
    {
        return $user->can('orders.create');
    }

    public function update(User $user, Order $order): bool
    {
        if ($order->isTransactionLocked()) {
            return $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)
                && $user->can('orders.update');
        }

        return $user->can('orders.update');
    }

    public function delete(User $user, Order $order): bool
    {
        return $user->can('orders.delete');
    }

    public function assignTransaction(User $user, Order $order): bool
    {
        if (! $user->can('orders.update')) {
            return false;
        }

        if (! $order->isTransactionLocked()) {
            return true;
        }

        if (app(AlreadyWhitelistedUnlockService::class)->canAssignFreshServiceReference($order)) {
            return true;
        }

        $pendingReference = request()->input('transaction_id');

        return is_string($pendingReference)
            && trim($pendingReference) !== ''
            && trim($pendingReference) === trim($order->transaction_id ?? '');
    }

    public function unlockTransaction(User $user, Order $order): bool
    {
        return $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN) && $order->isTransactionLocked();
    }

    public function correctTransaction(User $user, Order $order): bool
    {
        if (! $order->isTransactionLocked() || ! filled($order->transaction_id)) {
            return false;
        }

        return $user->hasAnyRole([
            RolePermissionSeeder::ROLE_SUPERADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ]);
    }

    public function assignSerial(User $user, Order $order): bool
    {
        return $user->can('incidents.update') && ! $order->isSerialLocked();
    }

    public function assignDeviceModel(User $user, Order $order): bool
    {
        return $user->can('incidents.update') && ! $order->hasDeviceModelAssigned();
    }

    public function unlockSerial(User $user, Order $order): bool
    {
        return $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN) && $order->isSerialLocked();
    }

    public function correctIdentity(User $user, Order $order): bool
    {
        if (! $user->can('orders.update')) {
            return false;
        }

        return $user->hasAnyRole([
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ]);
    }

    public function correctOrderIdentity(User $user, Order $order): bool
    {
        if (! $order->isAgentCorrectableIdentityOrder()) {
            return false;
        }

        return $this->correctIdentity($user, $order)
            || $user->can(RolePermissionSeeder::PERMISSION_CORRECT_ORDER_IDENTITY);
    }

    public function unlockProtectedIdentityFields(User $user, Order $order): bool
    {
        return $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)
            && $user->can('orders.update');
    }
}
