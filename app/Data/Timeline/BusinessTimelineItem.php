<?php

namespace App\Data\Timeline;

use App\Data\TimelineEvent;
use App\Enums\BusinessMilestoneType;
use App\Support\AppDateFormatter;
use App\Support\Timeline\ExternalCustomerCommunicationPresenter;
use App\Support\Timeline\TimelineCommunicationTitleMapper;
use Illuminate\Support\Carbon;

readonly class BusinessTimelineItem
{
    /**
     * @param  list<TimelineEvent>  $rawEvents
     * @param  list<string>  $searchText
     * @param  list<string>  $filterTags
     * @param  list<array{label: string, value: string}>  $displayFields
     * @param  list<string>  $actionBadges
     * @param  list<array{label: string, value: string}>  $technicalFields
     */
    public function __construct(
        public string $id,
        public BusinessMilestoneType $type,
        public Carbon $occurredAt,
        public string $title,
        public string $summary,
        public int $rawCount,
        public array $rawEvents,
        public array $searchText,
        public array $filterTags,
        public bool $isCluster = false,
        public array $displayFields = [],
        public array $actionBadges = [],
        public array $technicalFields = [],
        public bool $unifiedPresentation = false,
        public ?string $iconClass = null,
    ) {}

    public function matchesFilter(string $filterKey): bool
    {
        if ($filterKey === 'all') {
            return true;
        }

        return in_array($filterKey, $this->filterTags, true);
    }

    public function matchesQuery(string $query): bool
    {
        $needle = mb_strtolower(trim($query));

        if ($needle === '') {
            return true;
        }

        foreach ($this->searchText as $token) {
            if (str_contains(mb_strtolower($token), $needle)) {
                return true;
            }
        }

        return false;
    }

    public function isCommunication(): bool
    {
        return match ($this->type) {
            BusinessMilestoneType::OutboundEmail,
            BusinessMilestoneType::OutboundWhatsApp,
            BusinessMilestoneType::CustomerReply => true,
            default => false,
        };
    }

    public function communicationSummaryLine(): string
    {
        $channel = $this->type->label();
        $purpose = null;
        $source = null;

        foreach ($this->displayFields as $field) {
            $label = (string) ($field['label'] ?? '');
            $value = trim((string) ($field['value'] ?? ''));

            if ($value === '') {
                continue;
            }

            if ($purpose === null && in_array($label, ['Subject', 'Template'], true)) {
                $purpose = $value;
            }

            if ($source === null && $label === 'Source') {
                $source = $value;
            }
        }

        $title = trim($this->title);
        $head = $title === ''
            ? $channel
            : ((str_starts_with($title, $channel.' ·') || $title === $channel) ? $title : $channel.' · '.$title);

        if ($purpose !== null && ! str_contains($head, $purpose)) {
            $parts = array_map(trim(...), explode('·', $head));
            array_splice($parts, 1, 0, [$purpose]);
            $head = implode(' · ', $parts);
        } elseif ($source !== null && ! str_contains($head, $source)) {
            $head .= ' · '.$source;
        }

        return $head;
    }

    public function communicationStatusLabel(): ?string
    {
        $label = strtoupper(trim((string) ($this->rawEvents[0]->statusLabel ?? '')));

        return match ($label) {
            'SENT' => 'Sent',
            'FAILED' => 'Failed',
            default => null,
        };
    }

    public function timeLabel(): string
    {
        $today = AppDateFormatter::inAppTimezone(now())?->startOfDay();
        $eventDay = AppDateFormatter::inAppTimezone($this->occurredAt)?->startOfDay();

        if ($today !== null && $eventDay !== null && $eventDay->equalTo($today)) {
            return AppDateFormatter::format($this->occurredAt, 'h:i A') ?? $this->occurredAt->format('h:i A');
        }

        return AppDateFormatter::format($this->occurredAt, 'd M') ?? $this->occurredAt->format('d M');
    }

    /**
     * Compact row label. Repeated WhatsApp wording becomes a short message count.
     *
     * @return array{label: string, icon: ?string}
     */
    public function compactPresentation(): array
    {
        $label = trim($this->title);
        if ($this->isCommunication()) {
            $summaryLine = trim($this->communicationSummaryLine());
            if ($summaryLine !== '') {
                $label = $summaryLine;
            }
        }

        if (! $this->usesWhatsappMessageSummary($label)) {
            return ['label' => $label, 'icon' => null];
        }

        return [
            'label' => $this->whatsappMessageSummary(),
            'icon' => 'bi-whatsapp',
        ];
    }

    /**
     * Summary shown above an expanded card. Null when the card already shows it.
     */
    public function expandedSummary(): ?string
    {
        $summary = trim($this->summary);
        if ($summary === '' || $this->rawEvents === []) {
            return $summary === '' ? null : $summary;
        }

        foreach ($this->rawEvents as $event) {
            $bits = array_values(array_filter([
                trim($event->title),
                trim((string) $event->summary),
                trim((string) $event->contextLine),
                trim((string) $event->detail),
            ], fn (string $bit): bool => $bit !== ''));

            foreach ($event->summaryFields as $field) {
                $value = trim((string) ($field['value'] ?? ''));
                if ($value !== '') {
                    $bits[] = $value;
                }
            }

            foreach ($bits as $bit) {
                if ($bit === $summary || (mb_strlen($summary) >= 8 && str_contains($bit, $summary))) {
                    return null;
                }
            }
        }

        return $summary;
    }

    private function usesWhatsappMessageSummary(string $label): bool
    {
        if ($this->type !== BusinessMilestoneType::OutboundWhatsApp) {
            return false;
        }

        $primaryKey = (string) ($this->rawEvents[0]->dedupeKey ?? '');
        if (str_starts_with($primaryKey, ExternalCustomerCommunicationPresenter::DEDUPE_PREFIX)) {
            return false;
        }

        $lower = strtolower($label);
        if (substr_count($lower, 'whatsapp') >= 2) {
            return true;
        }

        return preg_match('/\d+\s+whatsapp|whatsapp template|sent whatsapp/', $lower) === 1;
    }

    private function whatsappMessageSummary(): string
    {
        $count = max(1, $this->rawCount);
        $noun = $count === 1 ? 'message' : 'messages';
        $purpose = $this->whatsappPurpose();

        return $purpose === '' ? $count.' '.$noun : $count.' '.$noun.' — '.$purpose;
    }

    private function whatsappPurpose(): string
    {
        foreach ($this->rawEvents as $event) {
            foreach ($event->summaryFields as $field) {
                $label = strtolower((string) ($field['label'] ?? ''));
                if (str_contains($label, 'key')) {
                    continue;
                }

                if (! str_contains($label, 'template') && ! str_contains($label, 'subject') && $label !== 'purpose') {
                    continue;
                }

                $human = $this->humanWhatsappPurpose((string) ($field['value'] ?? ''));
                if ($human !== '') {
                    return $human;
                }
            }

            foreach ([$event->title, (string) $event->summary] as $candidate) {
                $human = $this->humanWhatsappPurpose($candidate);
                if ($human !== '') {
                    return $human;
                }
            }
        }

        $summary = trim($this->summary);
        if (str_starts_with($summary, 'Latest: ')) {
            $summary = trim(substr($summary, strlen('Latest: ')));
        }

        return $this->humanWhatsappPurpose($summary);
    }

    private function humanWhatsappPurpose(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $lower = strtolower($value);
        if (in_array($lower, [
            'whatsapp',
            'whatsapp template sent',
            'sent whatsapp',
            'whatsapp_template_sent',
        ], true)) {
            return '';
        }

        if (str_starts_with($lower, 'sent by ') || str_starts_with($lower, 'latest:')) {
            return '';
        }

        if (preg_match('/^[a-z0-9_]+$/', $value) === 1) {
            $mapped = TimelineCommunicationTitleMapper::titleFor($value);
            $fallback = ucfirst(str_replace('_', ' ', $value)).' Sent';

            return $mapped === $fallback ? '' : $mapped;
        }

        return $value;
    }
}
