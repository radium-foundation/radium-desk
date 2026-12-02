<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HardwareTrackingUpdateMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $customerName,
        private readonly string $body,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Package tracking update',
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.hardware-tracking-update',
            with: [
                'customer_name' => $this->customerName,
                'body' => $this->body,
            ],
        );
    }
}
