<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailContactLink extends Model
{
    protected $table = 'email_contact_links';

    /** @var list<string> */
    protected $fillable = [
        'sender_email',
        'linked_order_id',
        'linked_customer_email',
        'linked_customer_phone',
        'linked_incident_id',
        'linked_by_user_id',
        'linked_at',
        'auto_link_suppressed',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'linked_at' => 'datetime',
            'auto_link_suppressed' => 'boolean',
        ];
    }

    public function linker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by_user_id');
    }
}