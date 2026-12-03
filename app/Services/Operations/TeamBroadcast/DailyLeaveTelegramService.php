<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Enums\LeaveDuration;
use App\Models\AgentPerformanceTelegramReceipt;
use App\Services\Operations\AgentPerformance\AgentPerformanceMessageChunker;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class DailyLeaveTelegramService
{
    public function __construct(
        private readonly ApprovedLeaveCoverage $coverage,
        private readonly TeamGroupBroadcastDelivery $delivery,
        private readonly AgentPerformanceMessageChunker $chunker,
    ) {}

    /**
     * @return array{status: string, reason: ?string, window_key: string, messages: list<string>}
     */
    public function run(?string $date, bool $dryRun): array
    {
        $day = $this->day($date);
        $windowKey = $day->toDateString();
        $messages = $this->messages($day);
        $base = [
            'window_key' => $windowKey,
            'messages' => $messages,
            'reason' => null,
        ];

        if ($dryRun) {
            return array_merge($base, [
                'status' => 'dry_run',
                'reason' => $messages === [] ? 'No approved leave. Nothing would be sent.' : null,
            ]);
        }

        if (! (bool) config('team_telegram_broadcasts.leave_enabled', false)) {
            return array_merge($base, [
                'status' => 'disabled',
                'reason' => 'Daily leave Telegram is disabled.',
                'messages' => [],
            ]);
        }

        if ($messages === []) {
            return array_merge($base, [
                'status' => 'silent',
                'reason' => 'No approved leave. Nothing was sent.',
            ]);
        }

        $chatId = $this->delivery->groupChatId();

        if ($chatId === null) {
            return array_merge($base, [
                'status' => 'blocked',
                'reason' => 'Group chat ID is missing or invalid. Nothing was sent.',
                'messages' => [],
            ]);
        }

        $outcome = $this->delivery->deliver(
            deliveryKind: AgentPerformanceTelegramReceipt::KIND_TEAM_DAILY_LEAVE,
            windowKey: $windowKey,
            audience: TeamGroupBroadcastDelivery::AUDIENCE_GROUP,
            targetId: $chatId,
            chunks: $messages,
        );

        return array_merge($base, [
            'status' => $outcome === 'failed' ? 'failed' : $outcome,
            'reason' => $outcome === 'failed' ? 'Daily leave Telegram was not sent.' : null,
            'messages' => $outcome === 'failed' ? [] : $messages,
        ]);
    }

    /**
     * @return list<string>
     */
    private function messages(Carbon $day): array
    {
        $rows = [];

        foreach ($this->coverage->forDate($day) as $leave) {
            $name = trim((string) $leave->user?->name);

            if ($name === '') {
                continue;
            }

            $rows[] = [
                'name' => $name,
                'user_id' => (int) $leave->user_id,
                'label' => ($leave->duration ?? LeaveDuration::FullDay)->label(),
            ];
        }

        usort($rows, fn (array $left, array $right): int => [$left['name'], $left['user_id']] <=> [$right['name'], $right['user_id']]);

        if ($rows === []) {
            return [];
        }

        $lines = [
            '🌴 On Leave Today · '.$day->timezone(AgentPerformanceWindow::TIMEZONE)->format('j M Y'),
            '',
        ];

        foreach ($rows as $row) {
            $lines[] = $row['name'].' — '.$row['label'];
        }

        return $this->chunker->chunk(implode("\n", $lines));
    }

    private function day(?string $date): Carbon
    {
        if ($date === null || $date === '') {
            return now()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        }

        $parsed = Carbon::createFromFormat('!Y-m-d', $date, AgentPerformanceWindow::TIMEZONE);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Date must be YYYY-MM-DD.');
        }

        return $parsed->startOfDay();
    }
}
