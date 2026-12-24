<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class EmailSuppression extends Model
{
    public const REASON_HARD_BOUNCE = 'hard_bounce';

    public const REASON_NXDOMAIN = 'nxdomain';

    public const REASON_ZOHO_IMPORT = 'zoho_import';

    public const REASON_MANUAL = 'manual';

    public const REASON_SOFT_BOUNCE_MAILBOX_FULL = 'soft_bounce_mailbox_full';

    public const SOURCE_ZEPTOMAIL_WEBHOOK = 'zeptomail_webhook';

    public const SOURCE_MX_GUARD = 'mx_guard';

    public const SOURCE_ZOHO_CSV = 'zoho_csv';

    public const SOURCE_ZEPTOMAIL_BACKFILL = 'zeptomail_backfill';

    protected $fillable = [
        'email',
        'reason',
        'diagnostic',
        'source',
        'suppressed_at',
        'released_at',
        'released_by',
        'hit_count',
        'last_blocked_at',
    ];

    protected function casts(): array
    {
        return [
            'suppressed_at' => 'datetime',
            'released_at' => 'datetime',
            'last_blocked_at' => 'datetime',
            'hit_count' => 'integer',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }

    public function isActive(): bool
    {
        return $this->released_at === null;
    }

    public function isTemporaryCooldown(): bool
    {
        return $this->reason === self::REASON_SOFT_BOUNCE_MAILBOX_FULL;
    }
}