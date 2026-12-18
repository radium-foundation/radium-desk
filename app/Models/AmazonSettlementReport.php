<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AmazonSettlementReport extends Model
{
    protected $fillable = [
        'report_id',
        'settlement_id',
        'marketplace_id',
        'currency',
        'settlement_start_at',
        'settlement_end_at',
        'deposit_at',
        'total_amount',
        'gross_sales',
        'amazon_fees',
        'refunds_amount',
        'ads_amount',
        'tcs_tds_amount',
        'reimbursements_amount',
        'other_adjustments',
        'line_count',
        'raw_report_document_id',
        'sync_status',
        'sync_error',
        'bank_reconciled_at',
        'bank_reference',
        'bank_reconciled_by',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'settlement_start_at' => 'datetime',
            'settlement_end_at' => 'datetime',
            'deposit_at' => 'datetime',
            'total_amount' => 'decimal:2',
            'gross_sales' => 'decimal:2',
            'amazon_fees' => 'decimal:2',
            'refunds_amount' => 'decimal:2',
            'ads_amount' => 'decimal:2',
            'tcs_tds_amount' => 'decimal:2',
            'reimbursements_amount' => 'decimal:2',
            'other_adjustments' => 'decimal:2',
            'line_count' => 'integer',
            'bank_reconciled_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AmazonSettlementLine::class);
    }

    public function bankReconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bank_reconciled_by');
    }

    public function isBankMatched(): bool
    {
        return $this->bank_reconciled_at !== null;
    }
}
