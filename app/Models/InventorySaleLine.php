<?php

namespace App\Models;

use App\Support\Inventory\PosLineAddons;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventorySaleLine extends Model
{
    protected $fillable = [
        'sale_id',
        'product_id',
        'variant_id',
        'addons',
        'qty',
        'unit_price',
        'gst_percentage',
        'discount',
        'tax',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'addons' => 'array',
            'qty' => 'integer',
            'unit_price' => 'decimal:2',
            'gst_percentage' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(InventorySale::class, 'sale_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(InventoryProductVariant::class, 'variant_id');
    }

    public function serials(): HasMany
    {
        return $this->hasMany(InventorySaleSerial::class, 'sale_line_id');
    }

    public function addonsSummary(): string
    {
        return PosLineAddons::summary($this->addons);
    }

    public function catalogLabel(): string
    {
        $sku = (string) ($this->product?->sku ?? '');
        $name = (string) ($this->product?->name ?? '');
        $label = $this->variant === null
            ? trim($sku.' — '.$name)
            : trim($sku.' / '.$this->variant->sku.' — '.$name.' ('.$this->variant->name.')');

        $summary = $this->addonsSummary();
        if ($summary !== '') {
            $label .= ' ['.$summary.']';
        }

        return $label;
    }
}
