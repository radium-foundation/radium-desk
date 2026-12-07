<?php

namespace App\Enums;

enum ExternalCustomerCommunicationStatus: string
{
    case Sent = 'sent';
    case Failed = 'failed';

    public function timelineLabel(): string
    {
        return match ($this) {
            self::Sent => 'SENT',
            self::Failed => 'FAILED',
        };
    }

    public function statusVariant(): string
    {
        return match ($this) {
            self::Sent => 'success',
            self::Failed => 'danger',
        };
    }
}
