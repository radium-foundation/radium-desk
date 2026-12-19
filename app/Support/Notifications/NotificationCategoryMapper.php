<?php

namespace App\Support\Notifications;

use App\Notifications\HighPriorityServiceCaseNotification;
use App\Notifications\IncomingCallAssistNotification;
use App\Notifications\LateLoginGateNotification;
use App\Notifications\LeaveAmendmentDecisionNotification;
use App\Notifications\LeaveAmendmentSubmittedNotification;
use App\Notifications\LeaveRequestDecisionNotification;
use App\Notifications\LeaveRequestSubmittedNotification;
use App\Notifications\NewEmailReceivedNotification;
use App\Notifications\OperationalAcplNotification;
use App\Notifications\OperationalCashEntryNotification;
use App\Notifications\OperationalChannelIngestRejectedNotification;
use App\Notifications\OperationalLowStockNotification;
use App\Notifications\OperationalShiprocketExceptionNotification;
use App\Notifications\RefundRequestDecisionNotification;
use App\Notifications\RefundRequestSubmittedNotification;
use App\Notifications\ServiceCaseAssignedNotification;
use App\Notifications\ServiceCaseCustomerRespondedNotification;
use App\Notifications\ServiceCaseReassignedNotification;
use App\Notifications\ShortAttendanceEveningReviewNotification;
use App\Notifications\SmartAssignmentUnassignedNotification;
use App\Notifications\TodoAssignedNotification;
use App\Notifications\TodoCompletedNotification;
use App\Notifications\TodoDigestNotification;
use App\Notifications\TodoEscalatedNotification;
use App\Notifications\TodoNudgedNotification;
use App\Notifications\TodoReminderDueNotification;

class NotificationCategoryMapper
{
    public const CATEGORY_ACTION_NEEDED = 'action_needed';

    public const CATEGORY_CASES_INBOX = 'cases_inbox';

    public const CATEGORY_OTHER = 'other';

    /** @var array<string, list<class-string>> */
    private const CATEGORY_TYPES = [
        self::CATEGORY_ACTION_NEEDED => [
            RefundRequestSubmittedNotification::class,
            RefundRequestDecisionNotification::class,
            LeaveRequestSubmittedNotification::class,
            LeaveRequestDecisionNotification::class,
            LeaveAmendmentSubmittedNotification::class,
            LeaveAmendmentDecisionNotification::class,
            LateLoginGateNotification::class,
            ShortAttendanceEveningReviewNotification::class,
            TodoReminderDueNotification::class,
            TodoAssignedNotification::class,
            TodoCompletedNotification::class,
            TodoNudgedNotification::class,
            TodoEscalatedNotification::class,
            TodoDigestNotification::class,
            OperationalLowStockNotification::class,
            OperationalShiprocketExceptionNotification::class,
            OperationalAcplNotification::class,
            OperationalCashEntryNotification::class,
            OperationalChannelIngestRejectedNotification::class,
        ],
        self::CATEGORY_CASES_INBOX => [
            HighPriorityServiceCaseNotification::class,
            ServiceCaseAssignedNotification::class,
            ServiceCaseReassignedNotification::class,
            ServiceCaseCustomerRespondedNotification::class,
            IncomingCallAssistNotification::class,
            NewEmailReceivedNotification::class,
            SmartAssignmentUnassignedNotification::class,
        ],
    ];

    public function categoryForType(string $notificationType): string
    {
        foreach (self::CATEGORY_TYPES as $category => $types) {
            if (in_array($notificationType, $types, true)) {
                return $category;
            }
        }

        return self::CATEGORY_OTHER;
    }

    public function iconClassForType(string $notificationType): string
    {
        return $this->iconClassForCategory($this->categoryForType($notificationType));
    }

    public function iconClassForCategory(string $category): string
    {
        return match ($category) {
            self::CATEGORY_ACTION_NEEDED => 'bi-exclamation-circle-fill text-warning',
            self::CATEGORY_CASES_INBOX => 'bi-chat-left-text-fill text-primary',
            default => 'bi-bell-fill text-secondary',
        };
    }

    public function labelForCategory(string $category): string
    {
        return match ($category) {
            self::CATEGORY_ACTION_NEEDED => 'Action Needed',
            self::CATEGORY_CASES_INBOX => 'Cases & Inbox',
            default => 'System & Updates',
        };
    }

    /**
     * @return list<string>
     */
    public function typesForCategory(string $category): array
    {
        if ($category === self::CATEGORY_OTHER) {
            return [];
        }

        return self::CATEGORY_TYPES[$category] ?? [];
    }

    /**
     * @param  list<string>  $categories
     * @return list<string>
     */
    public function typesForCategories(array $categories): array
    {
        $types = [];

        foreach ($categories as $category) {
            $types = array_merge($types, $this->typesForCategory($category));
        }

        return array_values(array_unique($types));
    }

    /**
     * @return list<string>
     */
    public function allCategorizedTypes(): array
    {
        return $this->typesForCategories([
            self::CATEGORY_ACTION_NEEDED,
            self::CATEGORY_CASES_INBOX,
        ]);
    }

    /**
     * @return list<string>
     */
    public static function filterableCategories(): array
    {
        return [
            'all',
            self::CATEGORY_ACTION_NEEDED,
            self::CATEGORY_CASES_INBOX,
            self::CATEGORY_OTHER,
        ];
    }
}