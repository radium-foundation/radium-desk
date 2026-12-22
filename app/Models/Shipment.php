<?php

namespace App\Models;

use App\Enums\ShipmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shipment extends Model
{
    protected $fillable = [
        'shipment_no',
        'commerce_order_id',
        'hardware_fulfilment_id',
        'inventory_sale_id',
        'provider',
        'status',
        'invoice_number',
        'serial_numbers',
        'pickup_location',
        'awb',
        'courier_id',
        'courier_name',
        'external_order_id',
        'external_shipment_id',
        'idempotency_key',
        'correlation_id',
        'create_snapshot',
        'failure_class',
        'attempts',
        'last_error',
        'provider_accepted_at',
        'awb_assigned_at',
        'pickup_requested_at',
        'label_url',
        'label_fetched_at',
        'manifest_id',
        'manifest_url',
        'manifest_generated_at',
        'last_reconciled_at',
        'provider_track_status',
        'provider_track_normalized',
        'provider_tracked_at',
        'last_scan_activity',
        'last_scan_location',
        'last_scan_at',
        'provider_edd_at',
        'provider_delivered_at',
        'tracking_url',
        'label_disk',
        'label_path',
        'label_source',
        'manifest_disk',
        'manifest_path',
        'dispatched_at',
        'dispatched_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'serial_numbers' => 'array',
            'create_snapshot' => 'array',
            'provider_accepted_at' => 'datetime',
            'awb_assigned_at' => 'datetime',
            'pickup_requested_at' => 'datetime',
            'label_fetched_at' => 'datetime',
            'manifest_generated_at' => 'datetime',
            'last_reconciled_at' => 'datetime',
            'provider_tracked_at' => 'datetime',
            'last_scan_at' => 'datetime',
            'provider_edd_at' => 'datetime',
            'provider_delivered_at' => 'datetime',
            'dispatched_at' => 'datetime',
        ];
    }

    public function commerceOrder(): BelongsTo
    {
        return $this->belongsTo(CommerceOrder::class);
    }

    public function hardwareFulfilment(): BelongsTo
    {
        return $this->belongsTo(HardwareFulfilment::class, 'hardware_fulfilment_id');
    }

    public function inventorySale(): BelongsTo
    {
        return $this->belongsTo(InventorySale::class, 'inventory_sale_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderBy('id');
    }

    public function isBound(): bool
    {
        return filled($this->external_order_id) && filled($this->external_shipment_id);
    }

    public function isExternal(): bool
    {
        return strtolower(trim((string) $this->provider)) === 'external';
    }

    public function hasUploadedLabel(): bool
    {
        return filled($this->label_path) && filled($this->label_disk);
    }

    public function hasUploadedManifest(): bool
    {
        return filled($this->manifest_path) && filled($this->manifest_disk);
    }
}
