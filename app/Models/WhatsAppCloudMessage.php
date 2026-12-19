<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppCloudMessage extends Model
{
    /** @var list<string> */
    public const NON_ACTIONABLE_INBOUND_TYPES = [
        'unsupported',
        'reaction',
        'system',
        'request_welcome',
        'sticker',
    ];

    protected $table = 'whatsapp_cloud_messages';

    /** @var list<string> */
    protected $fillable = [
        'wamid',
        'phone_number_id',
        'wa_id',
        'customer_phone',
        'contact_name',
        'direction',
        'message_type',
        'body',
        'context_wamid',
        'media_id',
        'media_mime',
        'media_sha256',
        'media_filename',
        'media_r2_key',
        'media_size_bytes',
        'media_status',
        'delivery_status',
        'error_code',
        'error_message',
        'sent_at',
        'delivered_at',
        'read_at',
        'media_expires_at',
        'raw_payload',
        'sent_by_user_id',
        'is_auto_reply',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'media_expires_at' => 'datetime',
            'media_size_bytes' => 'integer',
            'is_auto_reply' => 'boolean',
        ];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function isNonActionableInbound(): bool
    {
        if ($this->direction !== 'inbound') {
            return false;
        }

        return in_array((string) ($this->message_type ?? ''), self::NON_ACTIONABLE_INBOUND_TYPES, true);
    }

    /**
     * @param  Builder<WhatsAppCloudMessage>  $query
     * @return Builder<WhatsAppCloudMessage>
     */
    public function scopeActionableInbound(Builder $query): Builder
    {
        return $query
            ->where('direction', 'inbound')
            ->where(function (Builder $inner): void {
                $inner->whereNull('message_type')
                    ->orWhereNotIn('message_type', self::NON_ACTIONABLE_INBOUND_TYPES);
            });
    }

    public function unsupportedInboundNotice(): ?string
    {
        if ((string) ($this->message_type ?? '') !== 'unsupported') {
            return null;
        }

        $payload = $this->raw_payload;
        if (is_array($payload)) {
            $errors = $payload['errors'] ?? $payload['message']['errors'] ?? null;
            if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
                $title = trim((string) ($errors[0]['title'] ?? ''));
                if ($title !== '') {
                    return $title;
                }
            }
        }

        return 'Unsupported WhatsApp message';
    }
}