<?php

namespace App\Models;

use App\Enums\ApprovedRefundMethod;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\RefundDeductionProfile;
use App\Enums\RefundDifferenceReason;
use App\Enums\RefundRevokeCustomerOutcome;
use App\Enums\RefundStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class RefundRequest extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'order_id',
        'incident_id',
        'reference_no',
        'amount',
        'reason',
        'requester_remarks',
        'customer_preferred_method',
        'approved_refund_method',
        'status',
        'total_paid_amount',
        'already_refunded_amount',
        'maximum_refundable',
        'cancellation_charges',
        'gst_on_cancellation',
        'other_deduction',
        'total_deduction',
        'refund_amount',
        'deduction_profile_key',
        'partial_difference_reason',
        'partial_difference_notes',
        'refund_transaction_id',
        'execution_reference_no',
        'execution_transaction_id',
        'execution_remarks',
        'executed_by',
        'executed_at',
        'closed_at',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
        'revoke_customer_outcome',
        'revoke_wallet_reversal_reference',
        'revoke_wallet_reversal_transaction_id',
        'communication_channels',
        'deduction_snapshot',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'reject_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'total_paid_amount' => 'decimal:2',
            'already_refunded_amount' => 'decimal:2',
            'maximum_refundable' => 'decimal:2',
            'cancellation_charges' => 'decimal:2',
            'gst_on_cancellation' => 'decimal:2',
            'other_deduction' => 'decimal:2',
            'total_deduction' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'status' => RefundStatus::class,
            'customer_preferred_method' => CustomerPreferredRefundMethod::class,
            'approved_refund_method' => ApprovedRefundMethod::class,
            'deduction_profile_key' => RefundDeductionProfile::class,
            'partial_difference_reason' => RefundDifferenceReason::class,
            'communication_channels' => 'array',
            'deduction_snapshot' => 'array',
            'reviewed_at' => 'datetime',
            'executed_at' => 'datetime',
            'closed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'revoke_customer_outcome' => RefundRevokeCustomerOutcome::class,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function remarks(): MorphMany
    {
        return $this->morphMany(Remark::class, 'remarkable');
    }

    public function statutoryAdjustment(): HasOne
    {
        return $this->hasOne(RefundStatutoryAdjustment::class, 'refund_request_id');
    }

    public function returnExchangeCase(): HasOne
    {
        return $this->hasOne(ReturnExchangeCase::class, 'refund_request_id');
    }

    public function displayAmount(): float
    {
        if ($this->refund_amount !== null) {
            return (float) $this->refund_amount;
        }

        return (float) $this->amount;
    }

    public function effectiveTransactionId(): ?string
    {
        $execution = trim((string) ($this->execution_transaction_id ?? ''));
        if ($execution !== '') {
            return $execution;
        }

        $legacy = trim((string) ($this->refund_transaction_id ?? ''));

        return $legacy !== '' ? $legacy : null;
    }

    public function agentFacingRefundMethodLabel(): string
    {
        $rawApproved = strtolower(trim((string) ($this->attributes['approved_refund_method'] ?? '')));
        if ($rawApproved === 'razorpay') {
            return 'OPM (Razorpay)';
        }

        $approved = $this->approved_refund_method;
        if ($approved instanceof ApprovedRefundMethod) {
            return match ($approved) {
                ApprovedRefundMethod::Wallet => 'Radium Money (Wallet)',
                ApprovedRefundMethod::Cashfree => 'OPM (Cashfree)',
                ApprovedRefundMethod::BankTransfer, ApprovedRefundMethod::Upi => 'OPM (Bank / UPI)',
                ApprovedRefundMethod::Other => 'OPM',
            };
        }

        return match ($this->customer_preferred_method) {
            CustomerPreferredRefundMethod::Wallet => 'Radium Money (Wallet)',
            CustomerPreferredRefundMethod::Opm => 'OPM',
            default => 'OPM',
        };
    }

    public function sanitizedVerificationReference(): ?string
    {
        foreach ([
            $this->execution_transaction_id,
            $this->execution_reference_no,
            $this->refund_transaction_id,
        ] as $candidate) {
            $normalized = self::normalizeVerificationReference($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    public function agentFacingVerificationReferenceDetailLabel(): string
    {
        if ($this->usesWalletRefundMethod()) {
            return 'Wallet Ref';
        }

        return 'Payout / Ref ID';
    }

    public function agentFacingRefundAmountLabel(): string
    {
        $refundAmount = $this->displayAmount();
        $formatted = '₹'.number_format($refundAmount, 2);

        $totalPaid = (float) ($this->total_paid_amount ?? 0);
        if ($totalPaid <= 0 || $refundAmount >= $totalPaid) {
            return $formatted;
        }

        $storedDeduction = (float) ($this->total_deduction ?? 0);
        $impliedDeduction = $totalPaid - $refundAmount;
        $deduction = max($storedDeduction, $impliedDeduction);

        if ($deduction <= 0) {
            return $formatted;
        }

        return $formatted.' (₹'.number_format($deduction, 2).' deducted)';
    }

    private function usesWalletRefundMethod(): bool
    {
        if ($this->approved_refund_method === ApprovedRefundMethod::Wallet) {
            return true;
        }

        return $this->approved_refund_method === null
            && $this->customer_preferred_method === CustomerPreferredRefundMethod::Wallet;
    }

    private static function normalizeVerificationReference(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return null;
        }

        return preg_replace('/\s+/', ' ', $trimmed);
    }
}
