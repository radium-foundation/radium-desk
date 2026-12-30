<?php

namespace App\Services\WhatsAppCloud;

use App\Models\Order;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Support\Facades\Cache;

class WhatsAppMediaAutoReadService
{
    public const PAYLOAD_KEY = 'media_auto_read';

    private const FRESH_MINUTES = 15;

    public function __construct(
        private readonly WhatsAppMediaOrderExtractor $extractor,
        private readonly WhatsAppIraPhoneOwnership $ownership,
        private readonly WhatsAppIraOrderLookupService $orderLookup,
    ) {}

    public const ORDER_LOOKUP_REPLIED_PAYLOAD_KEY = 'order_lookup_replied';

    public static function repliedKey(WhatsAppCloudMessage $message): string
    {
        return 'whatsapp_cloud:media_auto_read:replied:'.$message->id;
    }

    public function shouldSuppressGenericMediaHandoff(WhatsAppCloudMessage $message): bool
    {
        $fresh = $message->fresh() ?? $message;

        if (Cache::has(self::repliedKey($fresh))) {
            return true;
        }

        $autoRead = data_get($fresh->raw_payload, self::PAYLOAD_KEY);
        if (! is_array($autoRead)) {
            return false;
        }

        if (($autoRead[self::ORDER_LOOKUP_REPLIED_PAYLOAD_KEY] ?? false) === true) {
            return true;
        }

        return filled($autoRead['resolved_order_code'] ?? null)
            && app(WhatsAppCloudQaAutoReplyService::class)->hasAutoReplySinceInbound($fresh);
    }

    public function shouldSkipMediaOrderLookup(WhatsAppCloudMessage $message): bool
    {
        $fresh = $message->fresh() ?? $message;

        if (Cache::has(self::repliedKey($fresh))) {
            return true;
        }

        $autoRead = data_get($fresh->raw_payload, self::PAYLOAD_KEY);
        if (is_array($autoRead) && ($autoRead[self::ORDER_LOOKUP_REPLIED_PAYLOAD_KEY] ?? false) === true) {
            return true;
        }

        return app(WhatsAppCloudQaAutoReplyService::class)->hasAutoReplySinceInbound($fresh);
    }

    public function markOrderLookupReplied(WhatsAppCloudMessage $message): void
    {
        $payload = is_array($message->raw_payload) ? $message->raw_payload : [];
        $autoRead = is_array($payload[self::PAYLOAD_KEY] ?? null) ? $payload[self::PAYLOAD_KEY] : [];
        $autoRead[self::ORDER_LOOKUP_REPLIED_PAYLOAD_KEY] = true;
        $payload[self::PAYLOAD_KEY] = $autoRead;
        $message->raw_payload = $payload;
        $message->saveQuietly();

        Cache::add(self::repliedKey($message), true, now()->addDay());
    }

    public function handle(WhatsAppCloudMessage $message, string $bytes): void
    {
        if (! $this->extractor->supports($message, $bytes) || ! $this->isFresh($message)) {
            return;
        }

        if (! Cache::add('whatsapp_cloud:media_auto_read:read:'.$message->id, true, now()->addDay())) {
            return;
        }

        $extracted = $this->extractor->extract($message, $bytes);
        if ($extracted === null) {
            return;
        }

        $orderCode = $this->resolveOrderCode($extracted, (string) $message->wa_id);

        $payload = is_array($message->raw_payload) ? $message->raw_payload : [];
        $payload[self::PAYLOAD_KEY] = $extracted + ['resolved_order_code' => $orderCode];
        $message->raw_payload = $payload;
        $message->saveQuietly();

        if ($orderCode !== null && ! $this->shouldSkipMediaOrderLookup($message)) {
            app(WhatsAppCloudQaAutoReplyService::class)->processMediaOrderLookup($message, $orderCode);
        }
    }

    private function isFresh(WhatsAppCloudMessage $message): bool
    {
        $cutoff = now()->subMinutes(self::FRESH_MINUTES);
        if ($message->created_at === null || $message->created_at->lt($cutoff)) {
            return false;
        }

        $sentAt = data_get($message->raw_payload, 'message.timestamp');

        return ! is_numeric($sentAt) || (int) $sentAt >= $cutoff->getTimestamp();
    }

    /**
     * One order code wins. Without one, serials must point at exactly one order the sender owns.
     *
     * @param  array{order_codes: list<string>, serial_numbers: list<string>, summary: string}  $extracted
     */
    private function resolveOrderCode(array $extracted, string $waId): ?string
    {
        if ($extracted['order_codes'] !== []) {
            return count($extracted['order_codes']) === 1 ? $extracted['order_codes'][0] : null;
        }

        if ($extracted['serial_numbers'] === []) {
            return null;
        }

        $owned = Order::query()
            ->whereIn('serial_number', $extracted['serial_numbers'])
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->filter(fn (Order $order): bool => $this->ownership->senderOwnsDeskOrder($waId, $order));

        if ($owned->count() !== 1) {
            return null;
        }

        $orderCode = strtoupper(trim((string) $owned->first()->order_id));

        return $this->orderLookup->extractOrderId($orderCode) === $orderCode ? $orderCode : null;
    }
}
