<?php

namespace App\Models;

use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\ServiceCaseClosureActorClass;
use App\Enums\ServiceCaseClosureSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceCaseClosureAttribution extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'incident_id',
        'closed_at',
        'actor_user_id',
        'actor_class',
        'source',
        'rule_code',
        'missed_by_user_id',
        'close_outcome_id',
    ];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'actor_class' => ServiceCaseClosureActorClass::class,
            'source' => ServiceCaseClosureSource::class,
            'rule_code' => ServiceCaseAutoCloseRule::class,
            'created_at' => 'datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function missedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'missed_by_user_id');
    }

    public function closeOutcome(): BelongsTo
    {
        return $this->belongsTo(ServiceCaseCloseOutcome::class, 'close_outcome_id');
    }
}
