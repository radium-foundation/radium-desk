<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppAutoReplyRule extends Model
{
    protected $table = 'whatsapp_auto_reply_rules';

    /** @var list<string> */
    protected $fillable = [
        'code',
        'phase',
        'segment',
        'category',
        'trigger_phrases',
        'reply_en',
        'reply_hi',
        'after_reply_action',
        'is_approved',
        'approved_by',
        'approved_at',
        'hit_count',
        'last_hit_at',
        'team_notes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'trigger_phrases' => 'array',
            'is_approved' => 'boolean',
            'approved_at' => 'datetime',
            'last_hit_at' => 'datetime',
        ];
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}