<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailInboxThreadState extends Model
{
    protected $fillable = [
        'thread_id',
        'assigned_to_user_id',
        'bucket_override',
        'last_inbound_at',
        'last_outbound_at',
        'needs_reply_dismissed_at',
        'needs_reply_dismissed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'last_inbound_at' => 'datetime',
            'last_outbound_at' => 'datetime',
            'needs_reply_dismissed_at' => 'datetime',
        ];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }
}