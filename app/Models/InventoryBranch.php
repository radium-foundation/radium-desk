<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryBranch extends Model
{
    protected $fillable = [
        'code',
        'name',
        'gstin',
        'is_active',
        'invoice_sequence',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'invoice_sequence' => 'integer',
        ];
    }

    public function serials(): HasMany
    {
        return $this->hasMany(InventorySerial::class, 'branch_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InventoryStockBalance::class, 'branch_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(InventorySale::class, 'branch_id');
    }

    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'inventory_user_branches', 'branch_id', 'user_id')
            ->withTimestamps();
    }

    public function displayName(): string
    {
        if ($this->presentsAsDelhi()) {
            return 'Delhi';
        }

        $name = trim((string) $this->name);

        return $name !== '' ? $name : (string) $this->code;
    }

    /**
     * Visible stand-in for a raw branch code. Delhi shows as "Delhi"; other codes stay unchanged.
     */
    public function codeLabel(): string
    {
        return $this->presentsAsDelhi() ? $this->displayName() : (string) $this->code;
    }

    /**
     * Dropdown label. Delhi is "Delhi". Other branches keep "CODE — Name".
     */
    public function codeAndNameLabel(): string
    {
        if ($this->presentsAsDelhi()) {
            return $this->displayName();
        }

        $code = (string) $this->code;
        $name = trim((string) $this->name);
        if ($name === '' || strcasecmp($name, $code) === 0) {
            return $code;
        }

        return $code.' — '.$name;
    }

    private function presentsAsDelhi(): bool
    {
        return strtoupper(trim((string) $this->code)) === 'DELHI-RETAIL'
            || strcasecmp(trim((string) $this->name), 'Delhi Retail') === 0;
    }
}
