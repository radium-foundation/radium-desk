<?php

namespace App\Support\Customer360;

use App\Enums\CommercialState;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Support\AppDateFormatter;

final class Customer360CompactStatusBarPresenter
{
    /**
     * @param  array<string, mixed>|null  $commercialState
     * @param  array<string, mixed>|null  $waitingStateCard
     * @return array{line: string, variant: string}
     */
    public function present(
        Incident $incident,
        ?array $commercialState,
        ?array $waitingStateCard,
        bool $isWaitingForCustomer,
    ): array {
        $state = is_array($commercialState) ? ($commercialState['state'] ?? null) : null;

        if ($state === CommercialState::CaseClosed->value) {
            return [
                'line' => $this->closedLine($commercialState),
                'variant' => 'closed',
            ];
        }

        if (is_array($waitingStateCard) || $isWaitingForCustomer) {
            $reason = is_array($waitingStateCard)
                ? ($waitingStateCard['reason_label'] ?? 'Waiting for customer')
                : 'Waiting for customer';

            return [
                'line' => 'Waiting · '.$reason,
                'variant' => 'waiting',
            ];
        }

        if (is_array($commercialState) && (bool) ($commercialState['show_banner'] ?? false)) {
            $headline = (string) ($commercialState['headline'] ?? $commercialState['label'] ?? 'Attention');
            $summary = trim((string) ($commercialState['summary'] ?? ''));
            $line = $summary !== '' ? $headline.' — '.$summary : $headline;

            return [
                'line' => $line,
                'variant' => (string) ($commercialState['banner_variant'] ?? 'warning'),
            ];
        }

        if (in_array($incident->status, [IncidentStatus::Closed, IncidentStatus::Resolved], true)) {
            return [
                'line' => 'Closed',
                'variant' => 'closed',
            ];
        }

        $issue = trim((string) ($incident->title ?: $incident->description ?: 'Open case'));

        return [
            'line' => $issue,
            'variant' => 'open',
        ];
    }

    /**
     * @param  array<string, mixed>  $commercialState
     */
    private function closedLine(array $commercialState): string
    {
        $closedBy = '—';
        $closedOn = '—';
        foreach ($commercialState['details'] ?? [] as $detail) {
            if (! is_array($detail)) {
                continue;
            }
            if (($detail['label'] ?? '') === 'Closed By' && filled($detail['value'] ?? null)) {
                $closedBy = Customer360AgentNamePresenter::displayFirstName((string) $detail['value'], null)
                    ?? (string) $detail['value'];
            }
            if (($detail['label'] ?? '') === 'Closed On' && filled($detail['value'] ?? null)) {
                $closedOn = (string) $detail['value'];
            }
        }

        $duration = filled($commercialState['resolved_duration_label'] ?? null)
            ? ' ('.(string) $commercialState['resolved_duration_label'].')'
            : '';

        $compactOn = $this->compactClosedOnLabel($closedOn);

        return 'Closed · '.$closedBy.' · '.$compactOn.$duration;
    }

    private function compactClosedOnLabel(string $closedOn): string
    {
        if ($closedOn === '—') {
            return $closedOn;
        }

        try {
            $parsed = \Illuminate\Support\Carbon::parse($closedOn, AppDateFormatter::timezone());

            return AppDateFormatter::format($parsed, 'd M, h:i A') ?? $closedOn;
        } catch (\Throwable) {
            return $closedOn;
        }
    }
}