<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppThreadNote extends Model
{
    protected $table = 'whatsapp_thread_notes';

    /** @var list<string> */
    protected $fillable = [
        'wa_id',
        'author_user_id',
        'service_case_id',
        'body',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }
}