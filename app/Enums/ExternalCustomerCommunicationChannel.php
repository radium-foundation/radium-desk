<?php

namespace App\Enums;

enum ExternalCustomerCommunicationChannel: string
{
    case Email = 'email';
    case WhatsApp = 'whatsapp';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'Email',
            self::WhatsApp => 'WhatsApp',
        };
    }

    public function timelineType(): TimelineEventType
    {
        return match ($this) {
            self::Email => TimelineEventType::Email,
            self::WhatsApp => TimelineEventType::WhatsApp,
        };
    }
}
