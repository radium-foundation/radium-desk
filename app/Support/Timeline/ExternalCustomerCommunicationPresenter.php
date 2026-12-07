<?php

namespace App\Support\Timeline;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationStatus;
use App\Models\ExternalCustomerCommunication;
use App\Support\AppDateFormatter;

final class ExternalCustomerCommunicationPresenter
{
    public const DEDUPE_PREFIX = 'external-communication:';

    public function dedupeKey(ExternalCustomerCommunication $row): string
    {
        return self::DEDUPE_PREFIX.$row->channel->value.':'.$row->id;
    }

    public function badge(ExternalCustomerCommunication $row): string
    {
        return $row->channel->label().' · '.$row->source_site->value;
    }

    public function narrative(ExternalCustomerCommunication $row): string
    {
        $status = $row->status->timelineLabel();

        if ($row->status === ExternalCustomerCommunicationStatus::Failed && filled($row->failure_reason)) {
            $status .= ' ('.trim((string) $row->failure_reason).')';
        }

        return $this->badge($row)
            .' — "'.trim($row->subject_or_template).'"'
            .' — '.$status
            .' at '.$this->exactIstTimestamp($row).'.';
    }

    public function exactIstTimestamp(ExternalCustomerCommunication $row): string
    {
        $formatted = AppDateFormatter::timelineDatetime($row->sent_at);

        return ($formatted ?? $row->sent_at?->timezone(AppDateFormatter::timezone())->format('d M Y • h:i A')).' IST';
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    public function summaryFields(ExternalCustomerCommunication $row): array
    {
        $subjectLabel = $row->channel === ExternalCustomerCommunicationChannel::WhatsApp
            ? 'Template'
            : 'Subject';

        $fields = [
            ['label' => 'Source', 'value' => $row->source_site->value],
            ['label' => $subjectLabel, 'value' => trim($row->subject_or_template)],
            ['label' => 'Status', 'value' => $row->status->timelineLabel()],
        ];

        if ($row->status === ExternalCustomerCommunicationStatus::Failed && filled($row->failure_reason)) {
            $fields[] = [
                'label' => 'Failure reason',
                'value' => trim((string) $row->failure_reason),
            ];
        }

        $fields[] = ['label' => 'Sent', 'value' => $this->exactIstTimestamp($row)];
        $fields[] = ['label' => 'Recipient', 'value' => trim($row->recipient)];
        $fields[] = ['label' => 'Event', 'value' => trim($row->event_type)];

        if (filled($row->preview)) {
            $fields[] = ['label' => 'Preview', 'value' => trim((string) $row->preview)];
        }

        return $fields;
    }
}
