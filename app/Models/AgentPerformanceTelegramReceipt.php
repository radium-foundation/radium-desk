<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentPerformanceTelegramReceipt extends Model
{
    public const KIND_AGENT_PERFORMANCE = 'agent_performance';

    public const KIND_TEAM_DAILY_LEAVE = 'team_daily_leave';

    public const KIND_TEAM_BIRTHDAY = 'team_birthday';

    public const KIND_TEAM_SHIFT_NO_LOGIN = 'team_shift_no_login';

    public const KIND_WEEKLY_MOBILE_USAGE = 'weekly_mobile_usage';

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
