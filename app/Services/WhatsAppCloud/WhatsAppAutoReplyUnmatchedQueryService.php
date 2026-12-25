<?php

namespace App\Services\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class WhatsAppAutoReplyUnmatchedQueryService
{
    /** @var list<string> */
    private const TINY_ACKS = ['ok', 'k', 'hm', 'yes', 'no', '?', '.'];

    /**
     * @return list<array{phrase: string, count: int, sample: string}>
     */
    public function topUnmatchedLastDays(int $days = 7, int $limit = 20): array
    {
        $days = max(1, min($days, 30));
        $limit = max(1, min($limit, 100));

        $cacheKey = sprintf('whatsapp_auto_reply_unmatched_top_%dd_%d', $days, $limit);

        try {
            return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($days, $limit): array {
                return $this->computeTopUnmatched($days, $limit);
            });
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<array{phrase: string, count: int, sample: string}>
     */
    private function computeTopUnmatched(int $days, int $limit): array
    {
        $cutoff = now()->subDays($days);

        $inbound = WhatsAppCloudMessage::query()
            ->where('direction', 'inbound')
            ->where('message_type', 'text')
            ->where('created_at', '>=', $cutoff)
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->orderBy('created_at')
            ->get(['id', 'body', 'wa_id', 'created_at']);

        if ($inbound->isEmpty()) {
            return [];
        }

        $autoReplies = WhatsAppCloudMessage::query()
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where('created_at', '>=', $cutoff)
            ->whereNotNull('wa_id')
            ->orderBy('created_at')
            ->get(['wa_id', 'created_at']);

        $repliesByWa = $autoReplies->groupBy('wa_id');

        /** @var array<string, array{count: int, sample: string}> $buckets */
        $buckets = [];

        foreach ($inbound as $message) {
            if ($this->hadAutoReplyWithinMinutes($message, $repliesByWa, 10)) {
                continue;
            }

            $phrase = $this->normalizePhrase((string) $message->body);
            if ($phrase === null || $phrase === '') {
                continue;
            }

            if (! isset($buckets[$phrase])) {
                $buckets[$phrase] = [
                    'count' => 0,
                    'sample' => $this->maskSample((string) $message->body),
                ];
            }

            $buckets[$phrase]['count']++;
        }

        return collect($buckets)
            ->map(fn (array $row, string $phrase) => [
                'phrase' => $phrase,
                'count' => (int) $row['count'],
                'sample' => (string) $row['sample'],
            ])
            ->sortByDesc('count')
            ->values()
            ->take($limit)
            ->all();
    }

    /**
     * @param  Collection<string, Collection<int, WhatsAppCloudMessage>>  $repliesByWa
     */
    private function hadAutoReplyWithinMinutes(
        WhatsAppCloudMessage $inbound,
        Collection $repliesByWa,
        int $minutes,
    ): bool {
        $waId = (string) ($inbound->wa_id ?? '');
        if ($waId === '') {
            return false;
        }

        $group = $repliesByWa->get($waId);
        if ($group === null || $group->isEmpty()) {
            return false;
        }

        $start = $inbound->created_at instanceof Carbon
            ? $inbound->created_at
            : Carbon::parse((string) $inbound->created_at);
        $end = $start->copy()->addMinutes($minutes);

        foreach ($group as $outbound) {
            $sentAt = $outbound->created_at instanceof Carbon
                ? $outbound->created_at
                : Carbon::parse((string) $outbound->created_at);

            if ($sentAt->greaterThanOrEqualTo($start) && $sentAt->lessThanOrEqualTo($end)) {
                return true;
            }
        }

        return false;
    }

    public function normalizePhrase(string $body): ?string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($body)) ?? '';
        if ($collapsed === '') {
            return null;
        }

        $lower = mb_strtolower($collapsed);
        $lower = rtrim($lower, '.,!?;:');

        if ($lower === '' || mb_strlen($lower) <= 2) {
            return null;
        }

        if (in_array($lower, self::TINY_ACKS, true)) {
            return null;
        }

        $masked = preg_replace('/\d{10,}/', '<PHONE>', $lower) ?? $lower;
        $masked = preg_replace('/\brb\d{3,}\b/u', '<ORDER_ID>', $masked) ?? $masked;

        return trim($masked);
    }

    public function maskSample(string $body): string
    {
        $sample = preg_replace('/\s+/u', ' ', trim($body)) ?? trim($body);
        $sample = preg_replace('/\d{10,}/', '<PHONE>', $sample) ?? $sample;
        $sample = preg_replace('/\bRB\d{3,}\b/u', '<ORDER_ID>', $sample) ?? $sample;

        return $sample;
    }
}