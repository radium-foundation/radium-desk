<?php

namespace App\Services\WhatsAppCloud;

use App\Models\Incident;
use App\Models\Order;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WhatsAppCloudInboxService
{
    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function threads(?string $search = null, int $limit = 40): array
    {
        $limit = max(1, min(100, $limit));
        $search = $search !== null ? trim($search) : '';

        $latestIdSub = $this->threadBaseQuery($search)
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy('wa_id');

        /** @var Collection<int, WhatsAppCloudMessage> $latestMessages */
        $latestMessages = WhatsAppCloudMessage::query()
            ->joinSub($latestIdSub, 'latest_threads', function ($join): void {
                $join->on('whatsapp_cloud_messages.id', '=', 'latest_threads.latest_id');
            })
            ->orderByDesc('whatsapp_cloud_messages.created_at')
            ->limit($limit)
            ->get([
                'whatsapp_cloud_messages.id',
                'whatsapp_cloud_messages.wa_id',
                'whatsapp_cloud_messages.customer_phone',
                'whatsapp_cloud_messages.contact_name',
                'whatsapp_cloud_messages.message_type',
                'whatsapp_cloud_messages.body',
                'whatsapp_cloud_messages.media_mime',
                'whatsapp_cloud_messages.created_at',
            ]);

        if ($latestMessages->isEmpty()) {
            return [];
        }

        $waIds = $latestMessages->pluck('wa_id')->unique()->values()->all();

        $lastInboundByWaId = WhatsAppCloudMessage::query()
            ->selectRaw('wa_id, MAX(created_at) as last_inbound_at')
            ->where('direction', 'inbound')
            ->whereIn('wa_id', $waIds)
            ->groupBy('wa_id')
            ->pluck('last_inbound_at', 'wa_id');

        $windowStart = now()->subHours(24);

        return $latestMessages
            ->map(function (WhatsAppCloudMessage $message) use ($lastInboundByWaId, $windowStart): array {
                $lastInboundRaw = $lastInboundByWaId->get($message->wa_id);
                $lastInboundAt = $lastInboundRaw !== null
                    ? Carbon::parse($lastInboundRaw)
                    : null;

                return [
                    'wa_id' => $message->wa_id,
                    'customer_phone' => $message->customer_phone,
                    'contact_name' => $message->contact_name,
                    'preview' => $this->messagePreview($message),
                    'created_at' => $message->created_at,
                    'last_inbound_at' => $lastInboundAt,
                    'within_24h_window' => $lastInboundAt !== null && $lastInboundAt->greaterThanOrEqualTo($windowStart),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     messages: list<array<string, mixed>>,
     *     customer_360_url: ?string,
     *     within_24h_window: bool,
     *     contact_name: ?string,
     *     customer_phone: ?string,
     * }
     */
    public function threadMessages(string $waId, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        $rows = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->sortBy('id')
            ->values();

        $latestInbound = $rows
            ->filter(fn (WhatsAppCloudMessage $m): bool => $m->direction === 'inbound')
            ->sortByDesc('id')
            ->first();

        $lastInboundAt = $latestInbound?->created_at;
        $withinWindow = $lastInboundAt !== null && $lastInboundAt->greaterThanOrEqualTo(now()->subHours(24));

        $contactName = $rows->sortByDesc('id')->first(fn (WhatsAppCloudMessage $m): bool => filled($m->contact_name))?->contact_name;
        $customerPhone = $rows->sortByDesc('id')->first()?->customer_phone;

        return [
            'messages' => $rows->map(fn (WhatsAppCloudMessage $m): array => $this->serializeMessage($m))->all(),
            'customer_360_url' => $this->resolveCustomer360Url($customerPhone),
            'within_24h_window' => $withinWindow,
            'contact_name' => $contactName,
            'customer_phone' => $customerPhone,
        ];
    }

    public function lastInboundAt(string $waId): ?Carbon
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        $at = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->where('direction', 'inbound')
            ->orderByDesc('id')
            ->value('created_at');

        return $at !== null ? Carbon::parse($at) : null;
    }

    public function within24HourReplyWindow(string $waId): bool
    {
        $lastInbound = $this->lastInboundAt($waId);

        return $lastInbound !== null && $lastInbound->greaterThanOrEqualTo(now()->subHours(24));
    }

    public function resolveCustomer360Url(?string $customerPhone): ?string
    {
        $phone = $customerPhone !== null ? trim($customerPhone) : '';
        if ($phone === '') {
            return null;
        }

        $normalized = $this->phoneNormalizer->customerPhoneFromWaId($phone);

        $incident = Incident::query()
            ->whereHas('order', static function (Builder $query) use ($normalized, $phone): void {
                $query->where('customer_phone', $normalized)
                    ->orWhere('customer_phone', $phone);
            })
            ->latest('id')
            ->first();

        if ($incident !== null) {
            return route('dashboard.service-cases.customer-360', $incident);
        }

        $order = Order::query()
            ->where(static function (Builder $query) use ($normalized, $phone): void {
                $query->where('customer_phone', $normalized)
                    ->orWhere('customer_phone', $phone);
            })
            ->latest('id')
            ->first();

        if ($order !== null) {
            return route('dashboard.orders.customer-360', $order);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMessage(WhatsAppCloudMessage $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'message_type' => $message->message_type,
            'body' => $message->body,
            'media_mime' => $message->media_mime,
            'media_filename' => $message->media_filename,
            'media_size_bytes' => $message->media_size_bytes,
            'media_status' => $message->media_status,
            'delivery_status' => $message->delivery_status,
            'error_message' => $message->error_message,
            'created_at' => $message->created_at?->toIso8601String(),
            'media_url' => $message->media_status === 'synced' && filled($message->media_r2_key)
                ? route('whatsapp-cloud.media', $message)
                : null,
        ];
    }

    private function threadBaseQuery(string $search): Builder
    {
        $query = WhatsAppCloudMessage::query();

        if ($search === '') {
            return $query;
        }

        $like = '%'.$search.'%';
        $digits = $this->phoneNormalizer->normalizeWaId($search);

        return $query->where(function (Builder $inner) use ($like, $digits, $search): void {
            $inner->where('wa_id', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)
                ->orWhere('contact_name', 'like', $like);

            if ($digits !== '' && $digits !== $search) {
                $inner->orWhere('wa_id', 'like', '%'.$digits.'%')
                    ->orWhere('customer_phone', 'like', '%'.$digits.'%');
            }
        });
    }

    private function messagePreview(WhatsAppCloudMessage $message): string
    {
        if ($message->message_type === 'text' && filled($message->body)) {
            return (string) $message->body;
        }

        if ($this->isImageMime($message)) {
            return '[Photo]';
        }

        return match ($message->message_type) {
            'image' => '[Photo]',
            'video' => '[Video]',
            'audio' => '[Audio]',
            'document' => '[Document]',
            default => filled($message->body) ? (string) $message->body : '[Message]',
        };
    }

    private function isImageMime(WhatsAppCloudMessage $message): bool
    {
        $mime = strtolower((string) ($message->media_mime ?? ''));

        return $mime !== '' && str_starts_with($mime, 'image/');
    }
}