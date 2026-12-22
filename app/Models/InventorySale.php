<?php

namespace App\Models;

use App\Enums\InventoryFinanceHandoffStatus;
use App\Enums\InventorySaleStatus;
use App\Support\Inventory\InventorySaleBuyerIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventorySale extends Model
{
    protected $fillable = [
        'sale_no',
        'idempotency_key',
        'invoice_number',
        'statutory_invoice_id',
        'branch_id',
        'customer_id',
        'buyer_name',
        'buyer_gstin',
        'billing_address',
        'billing_address_structured',
        'place_of_supply_state',
        'support_order_id',
        'status',
        'subtotal',
        'discount',
        'tax',
        'shipping_amount',
        'total',
        'payment_method',
        'payment_reference',
        'wallet_amount',
        'wallet_ledger_entry_id',
        'upi_intent_id',
        'finance_handoff_status',
        'finance_journal_id',
        'notes',
        'cancel_reason',
        'created_by',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => InventorySaleStatus::class,
            'finance_handoff_status' => InventoryFinanceHandoffStatus::class,
            'billing_address_structured' => 'array',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'shipping_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'wallet_amount' => 'decimal:2',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(InventoryBranch::class, 'branch_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(InventoryCustomer::class, 'customer_id');
    }

    public function supportOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'support_order_id');
    }

    public function statutoryInvoice(): BelongsTo
    {
        return $this->belongsTo(StatutoryInvoice::class, 'statutory_invoice_id');
    }

    public function financeJournal(): BelongsTo
    {
        return $this->belongsTo(FinanceJournal::class, 'finance_journal_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventorySaleLine::class, 'sale_id');
    }

    public function serials(): HasMany
    {
        return $this->hasMany(InventorySaleSerial::class, 'sale_id');
    }

    public function serialExchanges(): HasMany
    {
        return $this->hasMany(PosCustomerRequestedSerialExchange::class, 'inventory_sale_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function upiIntent(): BelongsTo
    {
        return $this->belongsTo(PosPaymentIntent::class, 'upi_intent_id');
    }

    public function shiprocketShipment(): HasOne
    {
        return $this->hasOne(Shipment::class, 'inventory_sale_id');
    }

    public function buyerNameForStatutory(): ?string
    {
        return InventorySaleBuyerIdentity::nameForStatutory($this);
    }

    public function displayBuyerName(): string
    {
        return InventorySaleBuyerIdentity::displayName($this);
    }
}
