<?php

namespace App\Support\Notifications;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Collection;

class OperationalNotificationRecipients
{
    public function __construct(
        private readonly InAppNotificationPolicy $policy,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function activeSuperAdmins(): Collection
    {
        return User::query()
            ->role(RolePermissionSeeder::ROLE_SUPERADMIN)
            ->where('is_active', true)
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    public function activeAdminsExcludingLeaveApprover(): Collection
    {
        return User::query()
            ->role([RolePermissionSeeder::ROLE_ADMIN, RolePermissionSeeder::ROLE_OPERATIONS_ADMIN])
            ->where('is_active', true)
            ->get()
            ->reject(fn (User $user): bool => $this->policy->isLeaveApprover($user))
            ->values();
    }

    /**
     * @return Collection<int, User>
     */
    public function leaveApprover(): Collection
    {
        $email = strtolower(trim((string) config('workforce.leave_approver.email', '')));

        if ($email === '') {
            return collect();
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)
            ->first();

        return $user === null ? collect() : collect([$user]);
    }
}