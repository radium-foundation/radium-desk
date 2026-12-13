<?php

namespace App\Support\Notifications;

use App\Enums\LateLoginGateInAppKind;
use App\Models\User;
use App\Notifications\AcplLowBalanceNotification;
use App\Notifications\CashBookEntryCreatedNotification;
use App\Notifications\LateLoginGateNotification;
use App\Notifications\LeaveRequestDecisionNotification;
use App\Notifications\LeaveRequestSubmittedNotification;
use App\Notifications\LowStockAlertNotification;
use App\Notifications\RefundRequestSubmittedNotification;
use App\Notifications\ShiprocketLowBalanceNotification;
use App\Notifications\TodoAssignedNotification;
use Database\Seeders\RolePermissionSeeder;

class InAppNotificationPolicy
{
    /**
     * @var list<class-string>
     */
    private const AGENT_ALLOWLIST = [
        LeaveRequestDecisionNotification::class,
        TodoAssignedNotification::class,
        LateLoginGateNotification::class,
    ];

    /**
     * @var list<class-string>
     */
    private const ADMIN_ALLOWLIST = [
        LeaveRequestDecisionNotification::class,
        TodoAssignedNotification::class,
        LateLoginGateNotification::class,
        LowStockAlertNotification::class,
        ShiprocketLowBalanceNotification::class,
    ];

    /**
     * @var list<class-string>
     */
    private const SHIPRA_ALLOWLIST = [
        RefundRequestSubmittedNotification::class,
        LeaveRequestSubmittedNotification::class,
        TodoAssignedNotification::class,
        LateLoginGateNotification::class,
        AcplLowBalanceNotification::class,
    ];

    /**
     * @var list<class-string>
     */
    private const SUPERADMIN_ALLOWLIST = [
        LateLoginGateNotification::class,
        CashBookEntryCreatedNotification::class,
        ShiprocketLowBalanceNotification::class,
        AcplLowBalanceNotification::class,
    ];

    public function minimalModeEnabled(): bool
    {
        return (bool) config('notifications.minimal_in_app_mode', true);
    }

    public function shouldSendInApp(User $recipient, object $notification): bool
    {
        if (! $this->minimalModeEnabled()) {
            return true;
        }

        $notificationClass = $notification::class;

        if ($notification instanceof LateLoginGateNotification) {
            return $this->lateLoginGateAllowed($recipient, $notification->inAppKind());
        }

        $allowlist = $this->allowlistFor($recipient);

        return in_array($notificationClass, $allowlist, true);
    }

    public function isLeaveApprover(User $user): bool
    {
        $email = strtolower(trim((string) config('workforce.leave_approver.email', '')));

        if ($email === '') {
            return false;
        }

        return strtolower(trim((string) $user->email)) === $email;
    }

    private function lateLoginGateAllowed(User $recipient, LateLoginGateInAppKind $kind): bool
    {
        return match (true) {
            $this->isLeaveApprover($recipient) => $kind === LateLoginGateInAppKind::LoginLockEscalation,
            $recipient->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN) => $kind === LateLoginGateInAppKind::LoginLockEscalation,
            $recipient->hasRole(RolePermissionSeeder::ROLE_ADMIN),
            $recipient->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN) => in_array($kind, [
                LateLoginGateInAppKind::LateLoginWarning,
                LateLoginGateInAppKind::LoginLockSubject,
                LateLoginGateInAppKind::LoginLockEscalation,
            ], true),
            $recipient->hasRole(RolePermissionSeeder::ROLE_AGENT) => in_array($kind, [
                LateLoginGateInAppKind::LateLoginWarning,
                LateLoginGateInAppKind::LoginLockSubject,
            ], true),
            default => false,
        };
    }

    /**
     * @return list<class-string>
     */
    private function allowlistFor(User $recipient): array
    {
        if ($this->isLeaveApprover($recipient)) {
            return self::SHIPRA_ALLOWLIST;
        }

        if ($recipient->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return self::SUPERADMIN_ALLOWLIST;
        }

        if ($recipient->hasRole(RolePermissionSeeder::ROLE_ADMIN)
            || $recipient->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN)) {
            return self::ADMIN_ALLOWLIST;
        }

        if ($recipient->hasRole(RolePermissionSeeder::ROLE_AGENT)) {
            return self::AGENT_ALLOWLIST;
        }

        return [];
    }
}
