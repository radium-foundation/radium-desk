<?php

namespace App\Models;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationSource;
use App\Enums\ExternalCustomerCommunicationStatus;
use Illuminate\Database\Eloquent\Model;

class ExternalCustomerCommunication extends Model
{
    protected $fillable = [
        'idempotency_key',
        'source_site',
        'order_reference',
        'customer_phone',
        'customer_email',
        'channel',
        'event_type',
        'subject_or_template',
        'recipient',
        'status',
        'failure_reason',
        'preview',
        'sent_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'source_site' => ExternalCustomerCommunicationSource::class,
            'channel' => ExternalCustomerCommunicationChannel::class,
            'status' => ExternalCustomerCommunicationStatus::class,
            'sent_at' => 'datetime',
            'metadata' => 'array',
        ];
    }
}
