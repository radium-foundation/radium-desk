<?php

namespace App\Models;

use App\Enums\CashBookHandoverStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashBookHandover extends Model
{
    protected $fillable = [
        'from_user_id',
        'to_user_id',
        'amount',
        'handover_date',
        'remark',
        'status',
        'confirmed_by',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'handover_date' => 'date',
            'status' => CashBookHandoverStatus::class,
            'confirmed_at' => 'datetime',
        ];
    }

    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}