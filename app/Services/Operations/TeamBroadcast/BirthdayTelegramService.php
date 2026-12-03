<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\User;
use App\Services\Operations\AgentPerformance\AgentPerformanceMessageChunker;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class BirthdayTelegramService
{
    public function __construct(
        private readonly BirthdayMatcher $matcher,
        private readonly TeamGroupBroadcastDelivery $delivery,
        private readonly AgentPerformanceMessageChunker $chunker,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     window_key: string,
     *     messages: list<string>,
     *     sent: int,
     *     skipped: int,
     *     failed: int
     * }
     */
    public function run(?string $date, bool $dryRun): array
    {
        $day = $this->day($date);
        $windowKey = $day->toDateString();
        $people = $this->people($day);
        $messages = array_map(fn (User $user): string => $this->message($user), $people);
        $base = [
            'window_key' => $windowKey,
            'messages' => $messages,
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'reason' => null,
        ];

        if ($dryRun) {
            return array_merge($base, [
                'status' => 'dry_run',
                'reason' => $messages === [] ? 'No birthdays. Nothing would be sent.' : null,
            ]);
        }

        if (! (bool) config('team_telegram_broadcasts.birthday_enabled', false)) {
            return array_merge($base, [
                'status' => 'disabled',
                'reason' => 'Birthday Telegram is disabled.',
                'messages' => [],
            ]);
        }

        if ($people === []) {
            return array_merge($base, [
                'status' => 'silent',
                'reason' => 'No birthdays. Nothing was sent.',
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

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($people as $index => $user) {
            $outcome = $this->delivery->deliver(
                deliveryKind: AgentPerformanceTelegramReceipt::KIND_TEAM_BIRTHDAY,
                windowKey: $windowKey,
                audience: 'staff:'.$user->id,
                targetId: $chatId,
                chunks: $this->chunker->chunk($messages[$index]),
            );

            match ($outcome) {
                'sent' => $sent++,
                'skipped' => $skipped++,
                default => $failed++,
            };
        }

        return array_merge($base, [
            'status' => $failed > 0 ? 'partial' : ($sent > 0 ? 'sent' : 'skipped'),
            'sent' => $sent,
            'skipped' => $skipped,
            'failed' => $failed,
            'reason' => $failed > 0 ? 'Birthday Telegram was not fully sent.' : null,
        ]);
    }

    /**
     * @return list<User>
     */
    private function people(Carbon $day): array
    {
        $people = User::query()
            ->where('is_active', true)
            ->whereNotNull('date_of_birth')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(function (User $user) use ($day): bool {
                return $user->date_of_birth instanceof Carbon
                    && $this->matcher->matches($user->date_of_birth, $day);
            })
            ->values()
            ->all();

        return $people;
    }

    private function message(User $user): string
    {
        $name = trim((string) $user->name);

        if ($name === '') {
            $name = trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));
        }

        return '🎂🎉 Happy Birthday, '.$name.'! 🎉🎂';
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
