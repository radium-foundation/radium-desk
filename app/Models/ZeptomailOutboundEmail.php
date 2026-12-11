<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZeptomailOutboundEmail extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_OPENED = 'opened';

    public const STATUS_SOFT_BOUNCE = 'soft_bounce';

    public const STATUS_HARD_BOUNCE = 'hard_bounce';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'request_id',
        'message_id',
        'from_email',
        'from_name',
        'to_email',
        'to_name',
        'subject',
        'event_status',
        'bounce_reason',
        'order_id',
        'incident_id',
        'sent_at',
        'delivered_at',
        'bounced_at',
        'opened_at',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'bounced_at' => 'datetime',
            'opened_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function statusLabel(): string
    {
        return match ($this->event_status) {
            self::STATUS_DELIVERED => 'Delivered',
            self::STATUS_OPENED => 'Opened',
            self::STATUS_SOFT_BOUNCE, self::STATUS_HARD_BOUNCE => 'Bounced',
            self::STATUS_FAILED => 'Failed',
            default => 'Sent',
        };
    }

    public function isBounce(): bool
    {
        return in_array($this->event_status, [self::STATUS_SOFT_BOUNCE, self::STATUS_HARD_BOUNCE], true);
    }

    public static function inboxThreadId(int $id): string
    {
        return 'zeptomail:'.$id;
    }

    public static function idFromInboxThreadId(string $threadId): ?int
    {
        if (! str_starts_with($threadId, 'zeptomail:')) {
            return null;
        }

        $id = (int) substr($threadId, strlen('zeptomail:'));

        return $id > 0 ? $id : null;
    }
}