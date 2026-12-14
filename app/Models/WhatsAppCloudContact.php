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
        'linked_order_id',
        'linked_customer_phone',
        'linked_incident_id',
        'linked_by_user_id',
        'linked_at',
        'auto_link_suppressed',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_spam' => 'boolean',
            'marked_spam_at' => 'datetime',
            'needs_reply_dismissed_at' => 'datetime',
            'linked_at' => 'datetime',
            'auto_link_suppressed' => 'boolean',
        ];
    }

    public function markedSpamByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_spam_by');
    }
}