<?php

namespace Tests\Unit\Upi;

use App\Services\Upi\UpiWhatsappCaption;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UpiWhatsappCaptionTest extends TestCase
{
    #[Test]
    public function caption_is_four_lines_without_trailing_instructions(): void
    {
        $caption = UpiWhatsappCaption::forPayment('2500', '8434384343@upi', 'UPI-REQ-001');

        $this->assertSame(
            "Radium · Phil Technologies\nAmount: Rs 2500.00\nUPI ID: 8434384343@upi\nReference: UPI-REQ-001",
            $caption,
        );
        $this->assertSame(4, substr_count($caption, "\n") + 1);
    }
}
