<?php

namespace App\Models;

use App\Enums\UpiPaymentRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UpiPaymentRequest extends Model
{
    protected $fillable = [
        'public_ref',
        'tr',
        'status',
        'finance_bank_account_id',
        'upi_profile_id',
        'vpa_snapshot',
        'payee_name_snapshot',
        'amount',
        'currency',
        'upi_uri',
        'order_id',
        'customer_name',
        'customer_phone',
        'note',
        'created_by',
        'sent_via',
        'whatsapp_message_id',
        'utr',
        'verified_by',
        'verified_at',
        'bank_checked_at',
        'expires_at',
        'cancelled_at',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => UpiPaymentRequestStatus::class,
            'amount' => 'decimal:2',
            'verified_at' => 'datetime',
            'bank_checked_at' => 'datetime',
            'expires_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function financeBankAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceBankAccount::class, 'finance_bank_account_id');
    }

    public function upiProfile(): BelongsTo
    {
        return $this->belongsTo(FinanceBankAccountUpiProfile::class, 'upi_profile_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function receivingAccountLabel(): string
    {
        $account = $this->financeBankAccount;
        if ($account === null) {
            return 'Company account';
        }

        $lastFour = trim((string) $account->last_four);
        $bank = trim((string) $account->bank_name);

        return $lastFour !== ''
            ? sprintf('%s •••• %s', $bank !== '' ? $bank : 'Bank', $lastFour)
            : ($bank !== '' ? $bank : 'Company account');
    }
}
