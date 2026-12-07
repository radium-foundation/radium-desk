<?php

namespace App\Models;

use App\Enums\HardwareReviewFollowupStatus;
use App\Enums\HardwareReviewOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HardwareReviewFollowup extends Model
{
    protected $fillable = [
        'hardware_fulfilment_id',
        'order_id',
        'claimed_by',
        'claimed_at',
        'claimed_date_ist',
        'status',
        'outcome',
        'dismissed_by',
        'dismissed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'claimed_at' => 'datetime',
            'claimed_date_ist' => 'date',
            'dismissed_at' => 'datetime',
            'status' => HardwareReviewFollowupStatus::class,
            'outcome' => HardwareReviewOutcome::class,
        ];
    }

    public function fulfilment(): BelongsTo
    {
        return $this->belongsTo(HardwareFulfilment::class, 'hardware_fulfilment_id');
    }

    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function dismisser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }

    public function ownerName(): string
    {
        $name = trim((string) ($this->claimer?->name ?? ''));

        return $name !== '' ? $name : 'another agent';
    }
}
