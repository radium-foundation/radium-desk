<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceAutoLeaveIncident extends Model
{
    public const STATUS_REASON = 'auto_leave_non_login';

    public const OVERRIDE_STATUS_REASON = 'auto_leave_override_present';

    /**
     * Prefix stored in reversal_reason when an approved leave covers the day.
     * The leave request id is appended after a colon.
     */
    public const REVERSAL_REASON_APPROVED_LEAVE = 'reversed_by_approved_leave';

    protected $fillable = [
        'user_id',
        'work_date',
        'shift_start',
        'grace_minutes',
        'prior_incidents',
        'marked_at',
        'reversed_at',
        'reversed_by_user_id',
        'reversal_reason',
        'explanation_category',
        'explanation_text',
        'informed_manager',
        'informed_manager_name',
        'explanation_submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'grace_minutes' => 'integer',
            'prior_incidents' => 'integer',
            'marked_at' => 'datetime',
            'reversed_at' => 'datetime',
            'reversed_by_user_id' => 'integer',
            'informed_manager' => 'boolean',
            'explanation_submitted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    public function isReversedByApprovedLeave(): bool
    {
        return str_starts_with((string) $this->reversal_reason, self::REVERSAL_REASON_APPROVED_LEAVE);
    }

    public static function approvedLeaveReversalReason(int $leaveRequestId): string
    {
        return self::REVERSAL_REASON_APPROVED_LEAVE.':'.$leaveRequestId;
    }
}
