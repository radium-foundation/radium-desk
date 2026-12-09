<?php

namespace App\Models;

use App\Enums\LateLoginBlockStatus;
use App\Enums\LateLoginBlockTrigger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LateLoginUnblock extends Model
{
    protected $fillable = [
        'user_id',
        'work_date',
        'status',
        'trigger_type',
        'minutes_late',
        'monthly_late_count',
        'blocked_at',
        'last_attempt_at',
        'unblocked_by_user_id',
        'unblocked_at',
        'unblock_note',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'status' => LateLoginBlockStatus::class,
            'trigger_type' => LateLoginBlockTrigger::class,
            'minutes_late' => 'integer',
            'monthly_late_count' => 'integer',
            'blocked_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'unblocked_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function unblockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unblocked_by_user_id');
    }
}
