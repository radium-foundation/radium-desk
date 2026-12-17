<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CentralWalletManualCreditRequest extends Model
{
    public const CREDIT_TYPE_CASH_BALANCE = 'cash_balance';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const REASON_GOODWILL_RESOLUTION = 'goodwill_resolution';

    public const REASON_CHARGEBACK_SETTLEMENT = 'chargeback_settlement';

    public const REASON_LEGACY_MIGRATION = 'legacy_migration';

    public const REASON_TEST_CREDIT = 'test_credit';

    public const REASON_OTHER = 'other';

    /**
     * @var array<string, string>
     */
    public const REASONS = [
        self::REASON_GOODWILL_RESOLUTION => 'Goodwill resolution',
        self::REASON_CHARGEBACK_SETTLEMENT => 'Chargeback settlement',
        self::REASON_LEGACY_MIGRATION => 'Legacy migration',
        self::REASON_TEST_CREDIT => 'Test credit',
        self::REASON_OTHER => 'Other',
    ];

    protected $fillable = [
        'credit_type',
        'customer_email',
        'customer_phone',
        'amount',
        'reason_category',
        'reason_note',
        'business_reference',
        'status',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'central_customer_id',
        'central_wallet_id',
        'ledger_entry_id',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason_category] ?? $this->reason_category;
    }

    public function statusBadgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_APPROVED => 'success',
            self::STATUS_REJECTED => 'danger',
            default => 'warning',
        };
    }
}
