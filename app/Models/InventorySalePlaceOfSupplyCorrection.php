<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventorySalePlaceOfSupplyCorrection extends Model
{
    public const EVENT_PLACE_OF_SUPPLY_CORRECTED = 'place_of_supply_corrected';

    public const UPDATED_AT = null;

    protected $fillable = [
        'inventory_sale_id',
        'sale_no',
        'actor_user_id',
        'previous_place_of_supply_state',
        'new_place_of_supply_state',
        'reason',
        'tax_classification_changed',
        'tax_review_acknowledged_at',
        'tax_review_acknowledged_by',
        'event_type',
    ];

    protected function casts(): array
    {
        return [
            'tax_classification_changed' => 'boolean',
            'tax_review_acknowledged_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(InventorySale::class, 'inventory_sale_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
