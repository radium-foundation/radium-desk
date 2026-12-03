<?php

namespace App\Models;

use App\Enums\WorkSessionEndReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkSessionTimeoutEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'occurred_at',
        'reason',
        'role_snapshot',
        'inactivity_seconds',
        'work_session_id',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'reason' => WorkSessionEndReason::class,
            'inactivity_seconds' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workSession(): BelongsTo
    {
        return $this->belongsTo(WorkSession::class);
    }
}
