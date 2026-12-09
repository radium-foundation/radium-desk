<?php

namespace App\Services\Customer360;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationStatus;
use App\Enums\NotificationChannelType;
use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Models\AuditLog;
use App\Models\ExternalCustomerCommunication;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\Integrations\ExternalCustomerCommunicationDeskDuplicateMatcher;
use App\Services\Notifications\NotificationAuditTrailService;
use App\Support\AppDateFormatter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class Customer360RecentCommunicationService
{
    public const LAST_SENT_DISPLAY_FORMAT = 'd M, h:i A';

    public function __construct(
        private readonly ExternalCustomerCommunicationDeskDuplicateMatcher $externalCommunications,
    ) {}

    /**
     * @return array{
     *     whatsapp: array<string, mixed>,
     *     email: array<string, mixed>,
     * }
     */
    public function forCustomerPhone(?string $customerPhone): array
    {
        if (! filled($customerPhone)) {
            return $this->emptyHistory();
        }

        $orderIds = Order::query()
            ->where('customer_phone', $customerPhone)
            ->pluck('id');

        if ($orderIds->isEmpty()) {
            return $this->emptyHistory();
        }

        return [
            'whatsapp' => $this->whatsappHistory($orderIds),
            'email' => $this->emailHistory($orderIds),
        ];
    }

    /**
     * Fold storefront communications, and Desk outgoing mail, into the phone summary.
     *
     * @param  array{whatsapp: array<string, mixed>, email: array<string, mixed>}  $communication
     * @return array{whatsapp: array<string, mixed>, email: array<string, mixed>}
     */
    public function includingExternalForOrder(Order $order, array $communication): array
    {
        $rows = $this->externalCommunications->visibleRows($order);

        $communication['whatsapp'] = $this->preferExternalChannel(
            $communication['whatsapp'] ?? $this->notSentState(),
            $rows->filter(
                fn (ExternalCustomerCommunication $row): bool => $row->channel === ExternalCustomerCommunicationChannel::WhatsApp,
            )->values(),
        );
        $communication['email'] = $this->preferExternalChannel(
            $communication['email'] ?? $this->notSentState(),
            $rows->filter(
                fn (ExternalCustomerCommunication $row): bool => $row->channel === ExternalCustomerCommunicationChannel::Email,
            )->values(),
        );
        $communication['email'] = $this->preferOutgoingEmail($order, $communication['email']);

        return $communication;
    }

    /**
     * @return array{
     *     whatsapp: array<string, mixed>,
     *     email: array<string, mixed>,
     * }
     */
    private function emptyHistory(): array
    {
        return [
            'whatsapp' => $this->notSentState(),
            'email' => $this->notSentState(),
        ];
    }

    /**
     * @param  Collection<int, int>  $orderIds
     * @return array<string, mixed>
     */
    private function whatsappHistory(Collection $orderIds): array
    {
        $lastSent = WhatsAppTemplateDispatch::query()
            ->whereIn('order_id', $orderIds)
            ->where('status', WhatsAppTemplateDispatchStatus::Sent)
            ->orderByDesc('dispatched_at')
            ->orderByDesc('id')
            ->first();

        if ($lastSent !== null) {
            return $this->sentState($lastSent->dispatched_at ?? $lastSent->created_at);
        }

        $lastFailed = WhatsAppTemplateDispatch::query()
            ->whereIn('order_id', $orderIds)
            ->where('status', WhatsAppTemplateDispatchStatus::Failed)
            ->orderByDesc('id')
            ->first();

        if ($lastFailed !== null) {
            return $this->failedState($lastFailed->error_message);
        }

        return $this->notSentState();
    }

    /**
     * @param  Collection<int, int>  $orderIds
     * @return array<string, mixed>
     */
    private function emailHistory(Collection $orderIds): array
    {
        $incidentIds = Incident::query()
            ->whereIn('order_id', $orderIds)
            ->pluck('id');

        if ($incidentIds->isEmpty()) {
            return $this->notSentState();
        }

        $logs = AuditLog::query()
            ->where('auditable_type', (new Incident)->getMorphClass())
            ->whereIn('auditable_id', $incidentIds)
            ->where('event', NotificationAuditTrailService::EVENT_DISPATCHED)
            ->orderByDesc('created_at')
            ->get(['created_at', 'new_values']);

        $lastSuccessAt = null;
        $lastFailureReason = null;

        foreach ($logs as $log) {
            foreach ($log->new_values['channel_results'] ?? [] as $record) {
                if (! is_array($record)) {
                    continue;
                }

                if (($record['channel'] ?? null) !== NotificationChannelType::Email->value) {
                    continue;
                }

                if (($record['status'] ?? '') === 'not_yet_configured') {
                    continue;
                }

                if (($record['success'] ?? false) === true) {
                    if ($lastSuccessAt === null) {
                        $lastSuccessAt = $this->resolveChannelTimestamp($record, $log->created_at);
                    }

                    continue;
                }

                if ($lastFailureReason === null) {
                    $message = $record['message'] ?? null;
                    $lastFailureReason = filled($message) ? (string) $message : null;
                }
            }
        }

        if ($lastSuccessAt !== null) {
            return $this->sentState($lastSuccessAt);
        }

        if ($lastFailureReason !== null) {
            return $this->failedState($lastFailureReason);
        }

        return $this->notSentState();
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  Collection<int, ExternalCustomerCommunication>  $rows
     * @return array<string, mixed>
     */
    private function preferExternalChannel(array $current, Collection $rows): array
    {
        $sent = $rows->first(
            fn (ExternalCustomerCommunication $row): bool => $row->status === ExternalCustomerCommunicationStatus::Sent,
        );

        if ($sent !== null) {
            return $this->preferSentAt($current, $sent->sent_at ?? $sent->created_at);
        }

        if (($current['status'] ?? '') === 'sent' || ($current['status'] ?? '') === 'failed') {
            return $current;
        }

        $failed = $rows->first(
            fn (ExternalCustomerCommunication $row): bool => $row->status === ExternalCustomerCommunicationStatus::Failed,
        );

        if ($failed !== null) {
            return $this->failedState($failed->failure_reason);
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function preferOutgoingEmail(Order $order, array $current): array
    {
        $order->loadMissing('incidents');
        $incidentIds = $order->incidents->pluck('id')->filter()->values();

        $scope = function (Builder $builder) use ($order, $incidentIds): void {
            $builder->where('order_id', $order->id);

            if ($incidentIds->isNotEmpty()) {
                $builder->orWhereIn('incident_id', $incidentIds);
            }
        };

        $sent = OutgoingEmailMessage::query()
            ->where($scope)
            ->where('status', OutgoingEmailMessageStatus::Sent)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        if ($sent !== null) {
            return $this->preferSentAt($current, $sent->sent_at ?? $sent->created_at);
        }

        if (($current['status'] ?? '') !== 'not_sent') {
            return $current;
        }

        $failed = OutgoingEmailMessage::query()
            ->where($scope)
            ->where('status', OutgoingEmailMessageStatus::Failed)
            ->orderByDesc('id')
            ->first();

        if ($failed !== null) {
            return $this->failedState($failed->error);
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function preferSentAt(array $current, ?CarbonInterface $sentAt): array
    {
        if (! $sentAt instanceof CarbonInterface) {
            return $current;
        }

        if (($current['status'] ?? '') === 'sent'
            && $current['last_sent_at'] instanceof CarbonInterface
            && $current['last_sent_at']->greaterThan($sentAt)) {
            return $current;
        }

        return $this->sentState($sentAt);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function resolveChannelTimestamp(array $record, ?CarbonInterface $fallback): ?CarbonInterface
    {
        $raw = $record['timestamp'] ?? null;

        if (is_string($raw) && $raw !== '') {
            try {
                return now()->parse($raw);
            } catch (\Throwable) {
                // Fall back to audit log timestamp.
            }
        }

        return $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    private function sentState(?CarbonInterface $sentAt): array
    {
        return [
            'status' => 'sent',
            'status_label' => 'SENT',
            'last_sent_at' => $sentAt,
            'last_sent_label' => AppDateFormatter::format($sentAt, self::LAST_SENT_DISPLAY_FORMAT),
            'failure_reason' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedState(?string $reason): array
    {
        return [
            'status' => 'failed',
            'status_label' => 'FAILED',
            'last_sent_at' => null,
            'last_sent_label' => null,
            'failure_reason' => filled($reason) ? $reason : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notSentState(): array
    {
        return [
            'status' => 'not_sent',
            'status_label' => 'NOT SENT',
            'last_sent_at' => null,
            'last_sent_label' => null,
            'failure_reason' => null,
        ];
    }
}
