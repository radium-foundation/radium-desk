<?php

namespace App\Services\Operations;

use App\Data\Operations\IraCommunicationInput;
use App\Data\Operations\IraMorningBriefing;
use App\Data\Operations\IraOperationalRisk;
use App\Data\Operations\IraOwnerReportData;
use App\Data\Operations\ProductionCriticalAlert;
use App\Data\Operations\SupportAppointmentReminderCandidate;
use App\Data\Operations\SupportSlotReminderItem;
use App\Data\Operations\TeamWorkBriefing;
use App\Enums\AI\AIRiskLevel;
use App\Enums\IraNotificationType;
use App\Enums\NotificationChannelType;
use App\Enums\OperationQueue;
use App\Enums\OperationsHealthStatus;
use App\Enums\SupportAppointmentTimeSlot;
use App\Models\Incident;
use App\Models\IraNotification;
use App\Models\User;
use App\Services\Dashboard\DashboardSnapshot;
use App\Services\Notifications\IraNotificationCategoryMapper;
use App\Services\Notifications\NotificationAuthorityService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientResolver;
use App\Services\Telegram\TelegramBotService;
use App\Support\AppDateFormatter;
use App\Support\Operations\AppointmentReminderMessageContext;
use App\Support\Telegram\TelegramOperationalLinkFormatter;
use App\Support\Telegram\TelegramTextLinkEntityBuilder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Ira operational Telegram communication layer.
 *
 * Owns Telegram delivery for:
 * - Smart assignment alerts (team members)
 * - Daily operational briefings (owners)
 * - High-priority operational risk alerts (owners / ops admins)
 *
 * The standard {@see NotificationDispatcher} stack
 * (email, WhatsApp, desktop, incident TelegramChannel) remains responsible for
 * customer-facing and general app notifications.
 */
class IraCommunicationService
{
    /**
     * @var list<string>
     */
    private const HIGH_PRIORITY_RISK_KEYS = [
        'customer.sla_danger',
        'workload.low_staffing',
        'workload.high_open_cases',
    ];

    public function __construct(
        private readonly IraNotificationService $notificationService,
        private readonly TelegramBotService $telegramBot,
        private readonly OperationsRoleService $roleService,
        private readonly OperationsIntegrationHealthService $integrationHealthService,
        private readonly IraBriefingFormatter $briefingFormatter,
        private readonly IraOwnerReportFormatter $ownerReportFormatter,
        private readonly TeamWorkBriefingFormatter $teamBriefingFormatter,
        private readonly NotificationRecipientResolver $recipientResolver,
        private readonly NotificationAuthorityService $notificationAuthority,
        private readonly IraNotificationPolicyService $notificationPolicy,
        private readonly IraOperationalQuietHoursService $operationalQuietHours,
        private readonly AdminOperationalQuietHoursService $adminOperationalQuietHours,
        private readonly IraAdminOpsDigestContextService $adminOpsDigestContext,
        private readonly IraReadyQueueDigestContextService $readyQueueDigestContext,
        private readonly TelegramOperationalLinkFormatter $operationalLinkFormatter,
        private readonly TelegramTextLinkEntityBuilder $textLinkEntityBuilder,
    ) {}

    /**
     * @return list<IraNotification>
     */
    public function dispatch(IraCommunicationInput $input): array
    {
        $results = [];

        foreach ($this->resolveRecipients($input) as $user) {
            if (! $this->isImportantEnough($input)) {
                continue;
            }

            if ($this->isOnCooldown($user, $input)) {
                continue;
            }

            if ($this->shouldSuppressRoutineOperationalTelegram($user, $input)) {
                continue;
            }

            [$title, $message] = $this->formatMessage($user, $input);

            $notification = $this->notificationService->create(
                user: $user,
                type: $input->event,
                title: $title,
                message: $message,
                payload: $this->buildPayload($input),
            );

            if (! $this->notificationAuthority->shouldDeliver(
                $user,
                IraNotificationCategoryMapper::toNotificationCategory($input->event),
                NotificationChannelType::Telegram,
                now(),
                iraTelegramBridge: true,
            )) {
                $results[] = $this->notificationService->markSkipped(
                    $notification,
                    'Telegram notifications disabled or chat ID not configured.',
                );

                continue;
            }

            if ($this->shouldDeferAssignmentTelegram($user, $input)) {
                $results[] = $this->notificationService->markSkipped(
                    $notification,
                    'Assignee is outside working hours; Telegram deferred.',
                );

                continue;
            }

            if ($this->shouldDeferReadyQueueDigestTelegram($user, $input)) {
                $results[] = $this->notificationService->markSkipped(
                    $notification,
                    'Recipient is outside working hours; Ready Queue digest deferred.',
                );

                continue;
            }

            if (! $this->telegramBot->isConfigured()) {
                $results[] = $this->notificationService->markFailed(
                    $notification,
                    'Telegram bot token is not configured.',
                );

                continue;
            }

            $telegramParts = $this->telegramMessageParts($user, $input, $message);
            $telegramEntities = $this->telegramEntities($user, $input, $message);
            $deliveryFailed = false;
            $deliveryError = null;

            $parseMode = $input->event === IraNotificationType::OwnerIntelligenceReport ? 'HTML' : null;

            foreach ($telegramParts as $partIndex => $part) {
                $sendResult = $this->telegramBot->sendMessage(
                    chatId: (string) $user->telegram_chat_id,
                    text: $part,
                    entities: $partIndex === 0 ? $telegramEntities : null,
                    parseMode: $parseMode,
                );

                if (! $sendResult->success) {
                    $deliveryFailed = true;
                    $deliveryError = (string) $sendResult->error;

                    break;
                }
            }

            if ($deliveryFailed) {
                $results[] = $this->notificationService->markFailed(
                    $notification,
                    (string) $deliveryError,
                );

                continue;
            }

            $results[] = $this->notificationService->markSent($notification);
            $this->recordCooldown($user, $input);
        }

        return $results;
    }

    /**
     * @return list<User>
     */
    public function dailyBriefingRecipients(): array
    {
        return $this->ownerUsers()->all();
    }

    /**
     * @return list<User>
     */
    public function opsDigestRecipients(): array
    {
        return $this->operationsAdminUsers()->all();
    }

    /**
     * @return list<User>
     */
    public function ownerIntelligenceRecipients(): array
    {
        return $this->ownerUsers()->all();
    }

    /**
     * @return list<IraNotification>
     */
    public function sendOwnerIntelligenceReport(User $user, IraOwnerReportData $report): array
    {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::OwnerIntelligenceReport,
            context: [
                'user_id' => $user->id,
                'report' => $report,
                'dedupe_key' => 'owner_intel:'.$report->date.':'.$report->period,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendReadyQueueDigest(): array
    {
        $count = $this->readyQueueDigestContext->readyQueueCount();

        if ($count <= 0) {
            return [];
        }

        $latest = $this->readyQueueDigestContext->latestServiceReference();
        $results = [];

        foreach ($this->operationsAdminUsers() as $user) {
            $results = [
                ...$results,
                ...$this->dispatch(new IraCommunicationInput(
                    event: IraNotificationType::ReadyQueueDigest,
                    context: [
                        'user_id' => $user->id,
                        'ready_queue_count' => $count,
                        'latest_service_reference' => $latest?->serviceReference,
                        'latest_agent_name' => $latest?->agentName,
                        'latest_added_at' => $latest?->addedAt?->toIso8601String(),
                        'dedupe_key' => $this->readyQueueDigestSlotKey(),
                    ],
                )),
            ];
        }

        return $results;
    }

    public function sendOpsDigest(User $user, IraMorningBriefing $briefing, string $period): array
    {
        $normalizedPeriod = $this->normalizeOpsDigestPeriod($period);
        $digestContext = $this->adminOpsDigestContext->build($briefing, $normalizedPeriod);

        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::OpsDigest,
            context: [
                'user_id' => $user->id,
                'briefing' => $briefing,
                'period' => $normalizedPeriod,
                'digest_context' => $digestContext,
                'dedupe_key' => 'ops_digest:'.$briefing->snapshot->date.':'.$normalizedPeriod,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendDailyBriefing(User $user, IraMorningBriefing $briefing): array
    {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::DailyBriefing,
            context: [
                'user_id' => $user->id,
                'briefing' => $briefing,
                'dedupe_key' => 'daily:'.$briefing->snapshot->date,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendTeamDailyBriefing(User $user, TeamWorkBriefing $briefing): array
    {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::TeamDailyBriefing,
            context: [
                'user_id' => $user->id,
                'briefing' => $briefing,
                'dedupe_key' => 'team_daily:'.$briefing->date,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendSupportAppointmentReminder(SupportAppointmentReminderCandidate $candidate): array
    {
        $appointment = $candidate->appointment->loadMissing('incident.order');
        $incident = $appointment->incident;
        $order = $incident?->order;
        $timeLabel = $candidate->startsAt->format('g:i A');
        $appointmentType = AppointmentReminderMessageContext::appointmentTypeLabel($incident);

        $context = [
            'user_id' => $candidate->engineer->id,
            'appointment_id' => $appointment->id,
            'incident_id' => $incident?->id,
            'engineer_name' => AppointmentReminderMessageContext::engineerDisplayName($candidate->engineer),
            'customer_name' => $order?->customer_name ?? 'Customer',
            'order_id' => $order?->order_id ?? 'Unknown',
            'appointment_time' => $timeLabel,
            'reminder_type' => $candidate->thresholdMinutes,
            'reminder_label' => $candidate->reminderLabel(),
        ];

        if ($appointmentType !== null) {
            $context['appointment_type'] = $appointmentType;
        }

        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::SupportAppointmentReminder,
            context: $context,
        ));
    }

    /**
     * @param  list<SupportSlotReminderItem>  $items
     * @return list<IraNotification>
     */
    public function sendSupportSlotReminder(
        User $user,
        SupportAppointmentTimeSlot $slot,
        array $items,
        ?string $date = null,
    ): array {
        $date ??= now()->toDateString();

        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::SupportSlotReminder,
            context: [
                'user_id' => $user->id,
                'slot' => $slot->value,
                'items' => array_map(
                    fn (SupportSlotReminderItem $item): array => $item->toArray(),
                    $items,
                ),
                'dedupe_key' => 'slot:'.$date.':'.$slot->value,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendManualAssignment(
        User $assignee,
        string $customer,
        string $device,
        string $time,
        string $caseReference,
        array $context = [],
    ): array {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::ManualAssignment,
            context: [
                'user_id' => $assignee->id,
                'customer' => $customer,
                'device' => $device,
                'time' => $time,
                'case' => $caseReference,
                'dedupe_key' => 'assignment:'.($context['incident_id'] ?? uniqid()).':'.$assignee->id,
                ...$context,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendReassignment(
        User $assignee,
        string $customer,
        string $device,
        string $time,
        string $caseReference,
        array $context = [],
    ): array {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::Reassignment,
            context: [
                'user_id' => $assignee->id,
                'customer' => $customer,
                'device' => $device,
                'time' => $time,
                'case' => $caseReference,
                'dedupe_key' => 'assignment:'.($context['incident_id'] ?? uniqid()).':'.$assignee->id,
                ...$context,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendSmartAssignment(
        User $assignee,
        string $customer,
        string $device,
        string $time,
        string $caseReference,
        array $context = [],
    ): array {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::SmartAssignment,
            context: [
                'user_id' => $assignee->id,
                'customer' => $customer,
                'device' => $device,
                'time' => $time,
                'case' => $caseReference,
                'assigned_by' => 'IRA',
                'dedupe_key' => 'assignment:'.($context['incident_id'] ?? $context['appointment_id'] ?? uniqid()).':'.$assignee->id,
                ...$context,
            ],
        ));
    }

    /**
     * @param  list<array{incident_id?: int|string|null, case: string, task?: string|null}>  $items
     * @param  array<string, mixed>  $context
     * @return list<IraNotification>
     */
    public function sendIraAssignmentBatch(
        User $assignee,
        array $items,
        array $context = [],
    ): array {
        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::IraAssignmentBatch,
            context: [
                'user_id' => $assignee->id,
                'items' => $items,
                'dedupe_key' => (string) ($context['dedupe_key'] ?? 'ira_assignment_batch:'.$assignee->id.':'.uniqid()),
                ...$context,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendCriticalAlerts(): array
    {
        $watchdog = app(ProductionWatchdogService::class);
        $gate = app(WatchdogCriticalAlertGate::class);
        $alerts = $watchdog->collectCriticalAlerts();
        $gate->syncResolved($alerts);
        $pending = [];

        foreach ($alerts as $alert) {
            if (! $gate->shouldNotify($alert)) {
                continue;
            }

            $pending[] = $alert;
        }

        if ($pending === []) {
            return [];
        }

        $delivered = $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::CriticalSystemAlert,
            context: count($pending) === 1
                ? $pending[0]->toContext()
                : $this->bundledCriticalAlertContext($pending),
        ));

        $sent = array_filter(
            $delivered,
            fn ($notification) => $notification->status->value === 'sent',
        );

        if ($sent !== []) {
            foreach ($pending as $alert) {
                $gate->markNotified($alert);
            }
        }

        return $delivered;
    }

    /**
     * One Telegram message for every alert that passed the gate in this tick.
     * Fingerprints stay per alert key via WatchdogCriticalAlertGate.
     *
     * @param  list<ProductionCriticalAlert>  $alerts
     * @return array<string, mixed>
     */
    private function bundledCriticalAlertContext(array $alerts): array
    {
        $keys = array_map(
            fn (ProductionCriticalAlert $alert): string => $alert->key,
            $alerts,
        );
        sort($keys);

        return [
            'label' => 'System',
            'message' => sprintf('%d critical alert(s) require attention.', count($alerts)),
            'affected_count' => array_sum(array_map(
                fn (ProductionCriticalAlert $alert): int => $alert->affectedCount,
                $alerts,
            )),
            'order_ids' => [],
            'dedupe_key' => 'watchdog:bundle:'.implode(',', $keys),
            'bundled_alerts' => array_map(
                fn (ProductionCriticalAlert $alert): array => $alert->toContext(),
                $alerts,
            ),
        ];
    }

    /**
     * @return list<IraNotification>
     */
    public function sendTeamAnnouncement(
        User $recipient,
        string $message,
        User $sender,
        ?string $subject = null,
    ): array {
        $dedupeKey = 'announcement:'.md5($message.':'.$recipient->id.':'.now()->timestamp);

        return $this->dispatch(new IraCommunicationInput(
            event: IraNotificationType::TeamAnnouncement,
            context: [
                'user_id' => $recipient->id,
                'message' => $message,
                'subject' => $subject,
                'sender_name' => $sender->name,
                'dedupe_key' => $dedupeKey,
                'force_notify' => true,
            ],
        ));
    }

    /**
     * @return list<IraNotification>
     */
    public function sendOperationalAlerts(IraMorningBriefing $briefing): array
    {
        $results = $this->sendRiskAlerts($briefing);
        $unassignedCount = $this->unassignedScheduledCount();

        if ($unassignedCount > 0) {
            $results = [
                ...$results,
                ...$this->dispatch(new IraCommunicationInput(
                    event: IraNotificationType::UnassignedScheduledWork,
                    context: [
                        'unassigned_scheduled' => $unassignedCount,
                        'dedupe_key' => 'unassigned_scheduled',
                        'message' => "{$unassignedCount} scheduled case(s) have no assignee.",
                    ],
                )),
            ];
        }

        return $results;
    }

    /**
     * @return list<IraNotification>
     */
    public function sendRiskAlerts(IraMorningBriefing $briefing): array
    {
        if ($this->operationalQuietHours->isQuietHours()) {
            return [];
        }

        $results = [];

        foreach ($this->highPriorityRisks($briefing) as $risk) {
            $type = $this->notificationTypeForRisk($risk);
            $results = [
                ...$results,
                ...$this->dispatch(new IraCommunicationInput(
                    event: $type,
                    insight: $risk,
                    context: ['dedupe_key' => $risk->key],
                )),
            ];
        }

        foreach ($this->integrationFailures() as $failure) {
            $results = [
                ...$results,
                ...$this->dispatch(new IraCommunicationInput(
                    event: IraNotificationType::IntegrationFailure,
                    context: $failure,
                )),
            ];
        }

        return $results;
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveRecipients(IraCommunicationInput $input): Collection
    {
        $explicitUserId = $input->context['user_id'] ?? null;

        if (is_numeric($explicitUserId)) {
            $user = User::query()
                ->where('is_active', true)
                ->find((int) $explicitUserId);

            return $user !== null ? collect([$user]) : collect();
        }

        return match ($input->event) {
            IraNotificationType::DailyBriefing,
            IraNotificationType::IntegrationFailure,
            IraNotificationType::CriticalSystemAlert => $this->ownerUsers(),
            IraNotificationType::RiskAlert,
            IraNotificationType::UnusualBacklog => collect(),
            IraNotificationType::UnassignedScheduledWork,
            IraNotificationType::WaitingCustomerRisk,
            IraNotificationType::TeamAvailabilityIssue,
            IraNotificationType::OpsDigest,
            IraNotificationType::ReadyQueueDigest => $this->operationsAdminUsers(),
            IraNotificationType::SmartAssignment,
            IraNotificationType::IraAssignmentBatch,
            IraNotificationType::ManualAssignment,
            IraNotificationType::Reassignment,
            IraNotificationType::TeamDailyBriefing,
            IraNotificationType::SupportSlotReminder,
            IraNotificationType::SupportAppointmentReminder,
            IraNotificationType::TeamAnnouncement => collect(),
        };
    }

    private function shouldDeferAssignmentTelegram(User $user, IraCommunicationInput $input): bool
    {
        if (! in_array($input->event, [
            IraNotificationType::ManualAssignment,
            IraNotificationType::Reassignment,
            IraNotificationType::SmartAssignment,
            IraNotificationType::IraAssignmentBatch,
        ], true)) {
            return false;
        }

        if ($this->isAdminOpsRecipient($user)) {
            return false;
        }

        $incident = $this->resolveIncidentFromInput($input);

        return ! $this->notificationPolicy->canNotifyNowWithContext(
            $user,
            $incident,
            $input->context,
        );
    }

    private function shouldDeferReadyQueueDigestTelegram(User $user, IraCommunicationInput $input): bool
    {
        if ($input->event !== IraNotificationType::ReadyQueueDigest) {
            return false;
        }

        return ! $this->readyQueueDigestContext->isRecipientEligible($user);
    }

    private function shouldSuppressIraReadyQueueAssignmentTelegram(User $user, IraCommunicationInput $input): bool
    {
        if (! $this->isAdminOpsRecipient($user)) {
            return false;
        }

        if ($input->event !== IraNotificationType::ManualAssignment) {
            return false;
        }

        $assignedBy = trim((string) ($input->context['assigned_by'] ?? ''));
        $overrideReason = (string) ($input->context['override_reason'] ?? '');

        return $assignedBy === 'IRA' && $overrideReason === 'shift_admin';
    }

    private function readyQueueDigestSlotKey(): string
    {
        $timezone = (string) config('app.schedule_timezone', config('app.timezone', 'Asia/Kolkata'));
        $at = now()->timezone($timezone);
        $slotMinute = $at->minute < 30 ? 0 : 30;

        return sprintf(
            'ready_queue_digest:%s:%02d:%02d',
            $at->toDateString(),
            $at->hour,
            $slotMinute,
        );
    }

    private function resolveIncidentFromInput(IraCommunicationInput $input): ?Incident
    {
        $incidentId = $input->context['incident_id'] ?? null;

        if (! is_numeric($incidentId)) {
            return null;
        }

        return Incident::query()->find((int) $incidentId);
    }

    private function isImportantEnough(IraCommunicationInput $input): bool
    {
        return match ($input->event) {
            IraNotificationType::DailyBriefing,
            IraNotificationType::TeamDailyBriefing,
            IraNotificationType::OpsDigest,
            IraNotificationType::ReadyQueueDigest,
            IraNotificationType::OwnerIntelligenceReport,
            IraNotificationType::SmartAssignment,
            IraNotificationType::IraAssignmentBatch,
            IraNotificationType::ManualAssignment,
            IraNotificationType::Reassignment,
            IraNotificationType::SupportSlotReminder,
            IraNotificationType::SupportAppointmentReminder,
            IraNotificationType::TeamAnnouncement => true,
            IraNotificationType::IntegrationFailure => true,
            IraNotificationType::CriticalSystemAlert => true,
            IraNotificationType::UnassignedScheduledWork => (int) ($input->context['unassigned_scheduled'] ?? $input->recommendation?->context['unassigned_scheduled'] ?? 0) > 0,
            IraNotificationType::WaitingCustomerRisk => $input->insight !== null,
            IraNotificationType::TeamAvailabilityIssue => $input->insight !== null,
            IraNotificationType::UnusualBacklog,
            IraNotificationType::RiskAlert => $input->insight !== null && $this->isHighPriorityRisk($input->insight),
        };
    }

    private function isHighPriorityRisk(IraOperationalRisk $risk): bool
    {
        if (! in_array($risk->key, self::HIGH_PRIORITY_RISK_KEYS, true)) {
            return false;
        }

        if ($risk->key === 'workload.low_staffing') {
            return (int) ($risk->context['available'] ?? 0) === 0;
        }

        return $risk->severity === AIRiskLevel::High
            || ($risk->key === 'customer.sla_danger' && (int) ($risk->context['overdue'] ?? 0) > 0);
    }

    private function isOnCooldown(User $user, IraCommunicationInput $input): bool
    {
        // Watchdog critical alerts use WatchdogCriticalAlertGate fingerprints
        // (send once / severity escalate / clear on resolve) — not time cooldowns.
        if ($input->event === IraNotificationType::CriticalSystemAlert) {
            return false;
        }

        if (in_array($input->event, [
            IraNotificationType::DailyBriefing,
            IraNotificationType::TeamDailyBriefing,
            IraNotificationType::OpsDigest,
            IraNotificationType::OwnerIntelligenceReport,
            IraNotificationType::SupportSlotReminder,
        ], true)) {
            return Cache::has($this->cooldownCacheKey($user, $input));
        }

        if ($input->event === IraNotificationType::SupportAppointmentReminder) {
            return false;
        }

        $cooldownMinutes = (int) config('ira.communication.cooldown_minutes', 60);

        if ($cooldownMinutes <= 0) {
            return false;
        }

        return Cache::has($this->cooldownCacheKey($user, $input));
    }

    private function recordCooldown(User $user, IraCommunicationInput $input): void
    {
        if ($input->event === IraNotificationType::CriticalSystemAlert) {
            return;
        }

        $ttlSeconds = in_array($input->event, [
            IraNotificationType::DailyBriefing,
            IraNotificationType::TeamDailyBriefing,
            IraNotificationType::OpsDigest,
            IraNotificationType::OwnerIntelligenceReport,
            IraNotificationType::SupportSlotReminder,
        ], true)
            ? max(60, now()->secondsUntilEndOfDay())
            : max(60, (int) config('ira.communication.cooldown_minutes', 60) * 60);

        Cache::put($this->cooldownCacheKey($user, $input), true, $ttlSeconds);
    }

    private function cooldownCacheKey(User $user, IraCommunicationInput $input): string
    {
        return sprintf(
            'ira:cooldown:%d:%s:%s',
            $user->id,
            $input->event->value,
            $input->dedupeKey(),
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatMessage(User $user, IraCommunicationInput $input): array
    {
        return match ($input->event) {
            IraNotificationType::DailyBriefing => $this->formatDailyBriefing($user, $input),
            IraNotificationType::OpsDigest => $this->formatOpsDigest($user, $input),
            IraNotificationType::ReadyQueueDigest => $this->formatReadyQueueDigest($input),
            IraNotificationType::OwnerIntelligenceReport => $this->formatOwnerIntelligenceReport($user, $input),
            IraNotificationType::TeamDailyBriefing => $this->formatTeamDailyBriefing($user, $input),
            IraNotificationType::SmartAssignment,
            IraNotificationType::ManualAssignment => $this->formatAssignment($input, 'New support assigned'),
            IraNotificationType::IraAssignmentBatch => $this->formatIraAssignmentBatch($input),
            IraNotificationType::Reassignment => $this->formatAssignment($input, '🔄 Support reassigned to you'),
            IraNotificationType::SupportSlotReminder => $this->formatSupportSlotReminder($input),
            IraNotificationType::SupportAppointmentReminder => $this->formatSupportAppointmentReminder($input),
            IraNotificationType::IntegrationFailure => $this->formatIntegrationFailure($input),
            IraNotificationType::CriticalSystemAlert => $this->formatCriticalSystemAlert($input),
            IraNotificationType::TeamAnnouncement => $this->formatTeamAnnouncement($input),
            default => $this->formatRiskAlert($input),
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatDailyBriefing(User $user, IraCommunicationInput $input): array
    {
        $briefing = $input->context['briefing'] ?? null;

        if (! $briefing instanceof IraMorningBriefing) {
            return ['Daily Ira Briefing', 'Ira briefing is unavailable.'];
        }

        $formatted = $this->briefingFormatter->format(
            briefing: $briefing,
            recipientFirstName: $user->firstName() ?: null,
        );

        return ['Daily Ira Briefing', $formatted->telegramMessage];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatOpsDigest(User $user, IraCommunicationInput $input): array
    {
        $briefing = $input->context['briefing'] ?? null;

        if (! $briefing instanceof IraMorningBriefing) {
            return ['Operations Summary', 'Operations summary is unavailable.'];
        }

        $period = $this->normalizeOpsDigestPeriod((string) ($input->context['period'] ?? 'morning'));
        $digestContext = is_array($input->context['digest_context'] ?? null)
            ? $input->context['digest_context']
            : [];

        $message = $this->briefingFormatter->formatOpsDigest(
            briefing: $briefing,
            period: $period,
            digestContext: $digestContext,
            recipientFirstName: $user->firstName() ?: null,
        );

        $title = $period === 'morning'
            ? 'Morning Operations Summary'
            : 'Evening Operations Summary';

        return [$title, $message];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatReadyQueueDigest(IraCommunicationInput $input): array
    {
        $count = (int) ($input->context['ready_queue_count'] ?? 0);
        $serviceReference = trim((string) ($input->context['latest_service_reference'] ?? ''));
        $agentName = trim((string) ($input->context['latest_agent_name'] ?? ''));
        $addedAt = $this->formatReadyQueueDigestAddedAt($input->context['latest_added_at'] ?? null);

        $lines = [
            'Ready Queue Update',
            '',
            'Ready Queue: '.$count,
            '',
            'Latest Service Ref: '.($serviceReference !== '' ? $serviceReference : '—'),
            'Agent: '.($agentName !== '' ? $agentName : '—'),
            'Added: '.$addedAt,
        ];

        return ['Ready Queue Update', implode("\n", $lines)];
    }

    private function formatReadyQueueDigestAddedAt(mixed $addedAt): string
    {
        if (! is_string($addedAt) || trim($addedAt) === '') {
            return '—';
        }

        try {
            $parsed = Carbon::parse($addedAt);
        } catch (\Throwable) {
            return '—';
        }

        return AppDateFormatter::format($parsed, 'g:i A') ?? '—';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatOwnerIntelligenceReport(User $user, IraCommunicationInput $input): array
    {
        $report = $input->context['report'] ?? null;

        if (! $report instanceof IraOwnerReportData) {
            return ['Owner Intelligence Report', 'Owner intelligence report is unavailable.'];
        }

        $parts = $this->ownerReportFormatter->formatTelegramMessages(
            report: $report,
            recipientFirstName: $user->firstName() ?: null,
        );

        $title = $report->period === 'evening'
            ? 'Owner Performance Report'
            : 'Owner Intelligence Report';

        return [$title, implode("\n\n---\n\n", $parts)];
    }

    /**
     * @return list<string>
     */
    private function telegramMessageParts(User $user, IraCommunicationInput $input, string $message): array
    {
        if ($input->event !== IraNotificationType::OwnerIntelligenceReport) {
            return [$message];
        }

        $report = $input->context['report'] ?? null;

        if (! $report instanceof IraOwnerReportData) {
            return [$message];
        }

        return $this->ownerReportFormatter->formatTelegramMessages(
            report: $report,
            recipientFirstName: $user->firstName() ?: null,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatTeamDailyBriefing(User $user, IraCommunicationInput $input): array
    {
        $briefing = $input->context['briefing'] ?? null;

        if (! $briefing instanceof TeamWorkBriefing) {
            return ['Team Daily Briefing', 'Work briefing is unavailable.'];
        }

        $message = $this->teamBriefingFormatter->format(
            briefing: $briefing,
            recipientFirstName: $user->firstName() ?: null,
        );

        return ['Team Daily Briefing', $message];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatAssignment(IraCommunicationInput $input, string $heading): array
    {
        $lines = [$heading, ''];

        $assignedBy = trim((string) ($input->context['assigned_by'] ?? ''));
        if ($assignedBy !== '') {
            $lines[] = 'Assigned by: '.$assignedBy;
        }

        $task = $input->context['task'] ?? null;
        if (is_string($task) && trim($task) !== '') {
            $lines[] = 'Task: '.trim($task);
        }

        if ($assignedBy !== '' || (is_string($task) && trim($task) !== '')) {
            $lines[] = '';
        }

        $lines[] = 'Customer: '.($input->context['customer'] ?? 'Unknown');
        $lines[] = 'Device: '.($input->context['device'] ?? 'Unknown');
        $lines[] = 'Time: '.($input->context['time'] ?? 'Unknown');
        $lines[] = 'Case: '.($input->context['case'] ?? 'Unknown');

        return ['Support Assigned', implode("\n", $lines)];
    }

    /**
     * @return list<array{type: string, offset: int, length: int, url: string}>|null
     */
    private function telegramEntities(User $user, IraCommunicationInput $input, string $message): ?array
    {
        if (! in_array($input->event, [
            IraNotificationType::ManualAssignment,
            IraNotificationType::Reassignment,
            IraNotificationType::SmartAssignment,
            IraNotificationType::IraAssignmentBatch,
        ], true)) {
            return null;
        }

        $incident = $this->resolveIncidentFromInput($input);

        if ($incident === null) {
            return null;
        }

        $caseReference = trim((string) ($input->context['case'] ?? $incident->reference_no ?? ''));

        if ($caseReference === '') {
            return null;
        }

        $url = $this->operationalLinkFormatter->incidentLink($user, $incident);

        if ($url === null) {
            return null;
        }

        $entities = $this->textLinkEntityBuilder->buildForText($message, [
            ['text' => $caseReference, 'url' => $url],
        ]);

        return $entities === [] ? null : $entities;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatIraAssignmentBatch(IraCommunicationInput $input): array
    {
        $lines = [
            '🤖 IRA assigned new support cases',
            '',
        ];

        $items = $input->context['items'] ?? [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $case = trim((string) ($item['case'] ?? ''));

            if ($case === '') {
                continue;
            }

            $task = trim((string) ($item['task'] ?? ''));
            $lines[] = $task !== ''
                ? '• '.$case.' – '.$task
                : '• '.$case;
        }

        $lines[] = '';
        $lines[] = 'Open Radium Desk to view your updated queue.';

        return ['IRA Assignment', implode("\n", $lines)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatSupportSlotReminder(IraCommunicationInput $input): array
    {
        $slot = SupportAppointmentTimeSlot::tryFrom((string) ($input->context['slot'] ?? ''));

        $heading = match ($slot) {
            SupportAppointmentTimeSlot::Morning => 'Morning Support Queue',
            SupportAppointmentTimeSlot::Afternoon => 'Afternoon Support Queue',
            SupportAppointmentTimeSlot::Evening => 'Evening Support Queue',
            default => 'Support Queue',
        };

        $lines = [
            $heading,
            '',
            'You have:',
            '',
        ];

        $items = $input->context['items'] ?? [];
        $index = 1;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $lines[] = sprintf(
                '%d. %s - %s',
                $index,
                (string) ($item['customer_name'] ?? 'Customer'),
                (string) ($item['device_model'] ?? 'Unknown'),
            );
            $index++;
        }

        if ($index === 1) {
            $lines[] = 'No scheduled support cases in this slot.';
        }

        $lines[] = '';
        $lines[] = 'Review in My Work.';

        return [$heading, implode("\n", $lines)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatSupportAppointmentReminder(IraCommunicationInput $input): array
    {
        $reminderLabel = (string) ($input->context['reminder_label'] ?? 'Appointment reminder');
        $appointmentType = $input->context['appointment_type'] ?? null;

        $lines = [
            '📅 Appointment Reminder',
            '',
            '⏰ '.$reminderLabel,
            '',
            '👤 '.(string) ($input->context['customer_name'] ?? 'Customer'),
            '',
            '📦 '.(string) ($input->context['order_id'] ?? 'Unknown'),
        ];

        if (is_string($appointmentType) && $appointmentType !== '') {
            $lines[] = '';
            $lines[] = '🛠 '.$appointmentType;
        }

        $lines[] = '';
        $lines[] = '🕒 '.(string) ($input->context['appointment_time'] ?? 'Unknown');
        $lines[] = '';
        $lines[] = '👨‍🔧 '.(string) ($input->context['engineer_name'] ?? 'Unknown');

        return ['Appointment Reminder', implode("\n", $lines)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatSmartAssignment(IraCommunicationInput $input): array
    {
        return $this->formatAssignment($input, 'New support assigned');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatRiskAlert(IraCommunicationInput $input): array
    {
        $risk = $input->insight;
        $title = $risk?->title ?? $input->event->label();
        $message = $risk?->message ?? ($input->context['message'] ?? 'Operational attention required.');

        return [$title, $message];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatCriticalSystemAlert(IraCommunicationInput $input): array
    {
        $bundled = $input->context['bundled_alerts'] ?? null;

        if (is_array($bundled) && count($bundled) >= 2) {
            return $this->formatBundledCriticalSystemAlerts($bundled);
        }

        $label = (string) ($input->context['label'] ?? 'System');
        $detail = (string) ($input->context['message'] ?? 'Critical system issue detected.');
        $affectedCount = (int) ($input->context['affected_count'] ?? 0);
        $orderIds = $input->context['order_ids'] ?? [];

        $lines = [
            '🚨 Critical Alert',
            '',
            "{$label}: {$detail}",
        ];

        if ($affectedCount > 0) {
            $lines[] = '';
            $lines[] = "Affected: {$affectedCount}";
        }

        if (is_array($orderIds) && $orderIds !== []) {
            $visible = array_slice(array_map('strval', $orderIds), 0, 5);
            $lines[] = 'Orders: '.implode(', ', $visible);

            if (count($orderIds) > 5) {
                $lines[] = '+'.(count($orderIds) - 5).' more';
            }
        }

        return ["{$label} Alert", implode("\n", $lines)];
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @return array{0: string, 1: string}
     */
    private function formatBundledCriticalSystemAlerts(array $alerts): array
    {
        $bullets = [];

        foreach ($alerts as $alert) {
            if (! is_array($alert)) {
                continue;
            }

            $bullets[] = $this->criticalAlertBullet($alert);
        }

        $header = '🚨 Critical Alerts ('.count($alerts).')';

        return ['Critical Alerts', $this->fitCriticalAlertMessage($header, $bullets)];
    }

    /**
     * @param  array<string, mixed>  $alert
     */
    private function criticalAlertBullet(array $alert): string
    {
        $label = (string) ($alert['label'] ?? 'System');
        $detail = (string) ($alert['message'] ?? 'Critical system issue detected.');
        $line = "• {$label}: {$detail}";
        $orderIds = $alert['order_ids'] ?? [];

        if (! is_array($orderIds) || $orderIds === []) {
            return $line;
        }

        $visible = array_slice(array_map('strval', $orderIds), 0, 5);
        $line .= ' (Orders: '.implode(', ', $visible);

        if (count($orderIds) > 5) {
            $line .= ', +'.(count($orderIds) - 5).' more';
        }

        return $line.')';
    }

    /**
     * @param  list<string>  $bullets
     */
    private function fitCriticalAlertMessage(string $header, array $bullets): string
    {
        $maxChars = 3800;
        $render = function (array $lines) use ($header): string {
            if ($lines === []) {
                return $header;
            }

            return $header."\n\n".implode("\n", $lines);
        };

        $message = $render($bullets);

        if (mb_strlen($message) <= $maxChars) {
            return $message;
        }

        $kept = [];

        foreach ($bullets as $bullet) {
            $candidate = [...$kept, $bullet];
            $remaining = count($bullets) - count($candidate);
            $lines = $candidate;

            if ($remaining > 0) {
                $lines[] = '+'.$remaining.' more';
            }

            if (mb_strlen($render($lines)) > $maxChars) {
                break;
            }

            $kept[] = $bullet;
        }

        $remaining = count($bullets) - count($kept);

        if ($remaining > 0) {
            $kept[] = '+'.$remaining.' more';
        }

        $message = $render($kept);

        if (mb_strlen($message) <= $maxChars) {
            return $message;
        }

        return mb_substr($message, 0, $maxChars);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatTeamAnnouncement(IraCommunicationInput $input): array
    {
        $subject = trim((string) ($input->context['subject'] ?? ''));
        $senderName = (string) ($input->context['sender_name'] ?? 'Management');
        $message = trim((string) ($input->context['message'] ?? ''));

        $lines = [
            $subject !== '' ? "📢 {$subject}" : '📢 Team Announcement',
            '',
            "From: {$senderName}",
            '',
            $message !== '' ? $message : 'No message body provided.',
        ];

        return ['Team Announcement', implode("\n", $lines)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formatIntegrationFailure(IraCommunicationInput $input): array
    {
        $integration = (string) ($input->context['label'] ?? 'Integration');
        $detail = (string) ($input->context['message'] ?? 'Integration health check failed.');

        return [
            "{$integration} Failure",
            "System issue detected:\n\n{$integration}: {$detail}",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(IraCommunicationInput $input): array
    {
        $context = $input->context;

        if (($context['briefing'] ?? null) instanceof IraMorningBriefing) {
            $context['briefing'] = $context['briefing']->toArray();
        }

        if (($context['briefing'] ?? null) instanceof TeamWorkBriefing) {
            $context['briefing'] = $context['briefing']->toArray();
        }

        if (($context['report'] ?? null) instanceof IraOwnerReportData) {
            $context['report'] = $context['report']->toArray();
        }

        return array_filter([
            'event' => $input->event->value,
            'insight' => $input->insight?->toArray(),
            'recommendation' => $input->recommendation?->toArray(),
            'context' => $context,
        ]);
    }

    /**
     * @return list<IraOperationalRisk>
     */
    private function highPriorityRisks(IraMorningBriefing $briefing): array
    {
        $filtered = [];

        foreach ($briefing->risks as $risk) {
            if (! $this->isHighPriorityRisk($risk)) {
                continue;
            }

            $filtered[] = $risk;
        }

        return $filtered;
    }

    private function notificationTypeForRisk(IraOperationalRisk $risk): IraNotificationType
    {
        return match ($risk->key) {
            'customer.high_waiting' => IraNotificationType::WaitingCustomerRisk,
            'team.unavailable', 'workload.low_staffing' => IraNotificationType::TeamAvailabilityIssue,
            'workload.high_open_cases' => IraNotificationType::UnusualBacklog,
            default => IraNotificationType::RiskAlert,
        };
    }

    private function unassignedScheduledCount(): int
    {
        $snapshot = DashboardSnapshot::load();

        return $snapshot
            ->incidentsForQueue(OperationQueue::Scheduled->value)
            ->filter(fn (Incident $incident): bool => $incident->assigned_to_user_id === null)
            ->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function integrationFailures(): array
    {
        $failures = [];

        foreach ($this->integrationHealthService->cards() as $card) {
            $status = OperationsHealthStatus::tryFrom((string) ($card['status'] ?? ''));

            if ($status !== OperationsHealthStatus::Failed) {
                continue;
            }

            $key = (string) ($card['key'] ?? 'integration');

            // Cashfree missing-order healing is owned by cashfree:auto-recover-missing.
            // That path notifies Ira only when automatic recovery fails, avoiding hourly noise.
            if ($key === 'cashfree' && (bool) config('cashfree.auto_recover.enabled', true)) {
                continue;
            }

            $failures[] = [
                'label' => (string) ($card['label'] ?? 'Integration'),
                'message' => (string) ($card['detail'] ?? 'Integration health warning.'),
                'dedupe_key' => 'integration:'.$key,
            ];
        }

        return $failures;
    }

    /**
     * @return Collection<int, User>
     */
    private function ownerUsers(): Collection
    {
        return $this->recipientResolver->ownerRecipients();
    }

    /**
     * @return Collection<int, User>
     */
    private function operationsAdminUsers(): Collection
    {
        return $this->recipientResolver->operationalRecipients();
    }

    private function isAdminOpsRecipient(User $user): bool
    {
        return $user->hasAnyRole([
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ]);
    }

    private function shouldSuppressRoutineOperationalTelegram(User $user, IraCommunicationInput $input): bool
    {
        if (! $this->isAdminOpsRecipient($user)) {
            return false;
        }

        if ($input->event === IraNotificationType::OpsDigest
            || $input->event === IraNotificationType::ReadyQueueDigest) {
            return false;
        }

        if ($this->shouldSuppressIraReadyQueueAssignmentTelegram($user, $input)) {
            return true;
        }

        if (in_array($input->event, [
            IraNotificationType::ManualAssignment,
            IraNotificationType::Reassignment,
            IraNotificationType::SmartAssignment,
            IraNotificationType::IraAssignmentBatch,
            IraNotificationType::TeamAnnouncement,
        ], true)) {
            return false;
        }

        if (! in_array($input->event, [
            IraNotificationType::TeamAvailabilityIssue,
            IraNotificationType::UnassignedScheduledWork,
        ], true)) {
            return false;
        }

        return $this->adminOperationalQuietHours->isQuietHours();
    }

    private function normalizeOpsDigestPeriod(string $period): string
    {
        return match ($period) {
            'morning', 'open' => 'morning',
            'evening', 'close' => 'evening',
            default => (int) now()->format('G') < 14 ? 'morning' : 'evening',
        };
    }

    private function resolveAssignmentRecipient(IraCommunicationInput $input): ?User
    {
        $userId = $input->context['user_id'] ?? null;

        if (! is_numeric($userId)) {
            return null;
        }

        return User::query()
            ->where('is_active', true)
            ->find((int) $userId);
    }
}
