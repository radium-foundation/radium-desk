<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class ShortLink extends Model
{
    protected $fillable = [
        'slug',
        'target_url',
        'target_url_hash',
        'title',
        'source',
        'is_static',
        'is_active',
        'click_count',
        'last_clicked_at',
        'expires_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_static' => 'boolean',
            'is_active' => 'boolean',
            'click_count' => 'integer',
            'last_clicked_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(now());
    }

    public function isResolvable(): bool
    {
        return $this->is_active && ! $this->isExpired();
    }

    public function recordClick(): void
    {
        static::query()->whereKey($this->id)->update([
            'click_count' => DB::raw('click_count + 1'),
            'last_clicked_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function publicUrl(): string
    {
        $scheme = (string) config('short_links.scheme', 'https');
        $domain = (string) config('short_links.domain', 'ra8.in');

        return $scheme.'://'.$domain.'/'.$this->slug;
    }

    public function sourceBadge(): string
    {
        if ($this->is_static || $this->source === 'short_io_import') {
            return $this->source === 'short_io_import' ? 'Import' : 'Static';
        }

        return match ($this->source) {
            'customer360_review' => 'Review',
            'short_io_import' => 'Import',
            default => $this->source ? ucfirst(str_replace('_', ' ', $this->source)) : 'Manual',
        };
    }
}
