<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppCloudContact extends Model
{
    protected $table = 'whatsapp_cloud_contacts';

    /** @var list<string> */
    protected $fillable = [
        'wa_id',
        'customer_phone',
        'is_spam',
        'marked_spam_by',
        'marked_spam_at',
        'needs_reply_dismissed_at',
        'needs_reply_dismissed_by_user_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_spam' => 'boolean',
            'marked_spam_at' => 'datetime',
            'needs_reply_dismissed_at' => 'datetime',
        ];
    }

    public function markedSpamByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_spam_by');
    }
}