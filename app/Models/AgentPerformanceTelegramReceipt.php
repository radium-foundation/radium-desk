<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentPerformanceTelegramReceipt extends Model
{
    public const KIND_AGENT_PERFORMANCE = 'agent_performance';

    protected $fillable = [
        'delivery_kind',
        'period',
        'window_key',
        'audience',
        'target_id',
        'telegram_message_id',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime',
        ];
    }
}
