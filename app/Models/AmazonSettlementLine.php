<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AmazonSettlementLine extends Model
{
    protected $fillable = [
        'amazon_settlement_report_id',
        'settlement_id',
        'line_hash',
        'transaction_type',
        'order_id',
        'merchant_order_id',
        'adjustment_id',
        'shipment_id',
        'marketplace_name',
        'amount_type',
        'amount_description',
        'amount',
        'category',
        'posted_at',
        'sku',
        'quantity_purchased',
        'fulfillment_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'posted_at' => 'datetime',
            'quantity_purchased' => 'integer',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(AmazonSettlementReport::class, 'amazon_settlement_report_id');
    }
}
