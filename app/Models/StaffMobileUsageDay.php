<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffMobileUsageDay extends Model
{
    protected $fillable = [
        'user_id',
        'usage_date',
        'login_count',
        'active_seconds',
        'action_count',
        'last_signal_at',
    ];

    protected function casts(): array
    {
        return [
            'login_count' => 'integer',
            'active_seconds' => 'integer',
            'action_count' => 'integer',
            'last_signal_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
