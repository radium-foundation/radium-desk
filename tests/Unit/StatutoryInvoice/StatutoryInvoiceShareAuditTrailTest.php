<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use Tests\TestCase;

class StatutoryInvoiceShareAuditTrailTest extends TestCase
{
    public function test_masks_recipient_as_domain_only(): void
    {
        $this->assertSame('***@example.com', StatutoryInvoiceShareAuditTrail::maskRecipient('customer@example.com'));
        $this->assertSame('redacted', StatutoryInvoiceShareAuditTrail::maskRecipient('not-an-email'));
    }
}
