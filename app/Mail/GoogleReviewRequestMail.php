<?php

namespace App\Mail;

use App\Services\BrandingService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class GoogleReviewRequestMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $customerName,
        private readonly string $branchLabel,
        private readonly string $reviewUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Share your experience with Radium',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.google-review-request',
            with: [
                'customer_name' => $this->customerName,
                'branch_label' => $this->branchLabel,
                'review_url' => $this->reviewUrl,
                'company_name' => app(BrandingService::class)->companyName(),
            ],
        );
    }
}
