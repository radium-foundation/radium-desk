<?php

namespace App\Support\Workforce;

use App\Models\User;
use App\Services\Operations\OperationsRoleService;
use App\Support\Device\DeviceClassResolver;
use Illuminate\Http\Request;

final class MobileLeaveOnlyAccess
{
    public function __construct(
        private readonly DeviceClassResolver $deviceClassResolver,
        private readonly OperationsRoleService $roleService,
    ) {}

    public function applies(?Request $request = null): bool
    {
        $request ??= request();

        $user = $request->user();

        if (! $user instanceof User) {
            return false;
        }

        if (! $this->deviceClassResolver->isMobile($request)) {
            return false;
        }

        if ($this->roleService->usesAdminQueues($user)) {
            return false;
        }

        return true;
    }
}