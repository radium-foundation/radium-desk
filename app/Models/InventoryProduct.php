<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryProduct extends Model
{
    protected $fillable = [
        'sku',
        'name',
        'hsn_code',
        'uqc',
        'gst_percentage',
        'unit_price',
        'mrp',
        'unit_cost',
        'reorder_level',
        'is_serialized',
        'tracks_batch',
        'is_active',
        'sell_on_radiumbox',
        'rd_service_available',
        'amc_available',
        'device_model_id',
    ];

    protected function casts(): array
    {
        return [
            'gst_percentage' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'mrp' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'reorder_level' => 'integer',
            'is_serialized' => 'boolean',
            'tracks_batch' => 'boolean',
            'is_active' => 'boolean',
            'sell_on_radiumbox' => 'boolean',
            'rd_service_available' => 'boolean',
            'amc_available' => 'boolean',
        ];
    }

    protected $attributes = [
        'sell_on_radiumbox' => true,
        'rd_service_available' => true,
        'amc_available' => true,
    ];

    public function deviceModel(): BelongsTo
    {
        return $this->belongsTo(DeviceModel::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(InventoryProductVariant::class, 'product_id');
    }

    public function serials(): HasMany
    {
        return $this->hasMany(InventorySerial::class, 'product_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InventoryStockBalance::class, 'product_id');
    }

    public function packaging(): HasOne
    {
        return $this->hasOne(InventoryProductPackaging::class, 'inventory_product_id');
    }

    public function priceFor(?InventoryProductVariant $variant = null): string
    {
        if ($variant !== null && $variant->unit_price !== null) {
            return (string) $variant->unit_price;
        }

        return (string) $this->unit_price;
    }
}
