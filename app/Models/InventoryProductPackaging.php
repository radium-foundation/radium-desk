<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryProductPackaging extends Model
{
    protected $table = 'inventory_product_packaging';

    protected $fillable = [
        'inventory_product_id',
        'gross_weight',
        'length',
        'breadth',
        'height',
        'weight_unit',
        'dimension_unit',
        'verified_by_user_id',
        'verified_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'gross_weight' => 'decimal:3',
            'length' => 'decimal:2',
            'breadth' => 'decimal:2',
            'height' => 'decimal:2',
            'verified_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'inventory_product_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    public function compactPackLabel(): string
    {
        $weightUnit = trim((string) ($this->weight_unit ?: 'kg'));
        $dimensionUnit = trim((string) ($this->dimension_unit ?: 'cm'));

        return $this->trimMeasuredNumber($this->gross_weight).' '.$weightUnit
            .' · '
            .$this->trimMeasuredNumber($this->length)
            .'×'.$this->trimMeasuredNumber($this->breadth)
            .'×'.$this->trimMeasuredNumber($this->height)
            .' '.$dimensionUnit;
    }

    private function trimMeasuredNumber(mixed $value): string
    {
        $number = trim((string) $value);
        if ($number === '' || ! str_contains($number, '.')) {
            return $number === '' ? '0' : $number;
        }

        $trimmed = rtrim(rtrim($number, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }
}
