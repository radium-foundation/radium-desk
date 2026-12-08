<?php

namespace App\Mail;

use App\Services\BrandingService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProductReviewRequestMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $customerName,
        private readonly string $productName,
        private readonly string $orderCode,
        private readonly string $reviewUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'How is your '.$this->productName.' working?',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.product-review-request',
            with: [
                'customer_name' => $this->customerName,
                'product_name' => $this->productName,
                'order_code' => $this->orderCode,
                'review_url' => $this->reviewUrl,
                'company_name' => app(BrandingService::class)->companyName(),
            ],
        );
    }
}
