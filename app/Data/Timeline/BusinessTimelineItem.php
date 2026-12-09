<?php

namespace App\Data\Timeline;

use App\Data\TimelineEvent;
use App\Enums\BusinessMilestoneType;
use App\Support\AppDateFormatter;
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
}
