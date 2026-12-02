<?php

namespace Tests\Unit\Interakt;

use App\Services\Interakt\InteraktDocumentHeader;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class InteraktDocumentHeaderTest extends TestCase
{
    public function test_accepts_a_single_https_pdf_url_and_basename(): void
    {
        $header = InteraktDocumentHeader::fromContext([
            'document_header' => [
                'url' => 'https://desk.test/provider/statutory-invoice-pdf/9?expires=1&signature=abc',
                'file_name' => 'INV-26.pdf',
            ],
        ]);

        $this->assertSame('INV-26.pdf', $header->fileName);
        $this->assertStringStartsWith('https://desk.test/', $header->url);
    }

    public function test_rejects_private_storage_paths_and_non_https_urls(): void
    {
        $this->assertFalse(InteraktDocumentHeader::isProviderHttpsUrl('http://desk.test/provider/statutory-invoice-pdf/9'));
        $this->assertFalse(InteraktDocumentHeader::isProviderHttpsUrl('https://localhost/provider/statutory-invoice-pdf/9'));
        $this->assertFalse(InteraktDocumentHeader::isProviderHttpsUrl('https://desk.test/storage/app/statutory-invoices/9.pdf'));
        $this->assertFalse(InteraktDocumentHeader::isProviderHttpsUrl('https://desk.test/statutory-invoices/9.pdf'));
        $this->assertFalse(InteraktDocumentHeader::isSafePdfFileName('../INV-26.pdf'));
        $this->assertFalse(InteraktDocumentHeader::isSafePdfFileName('statutory-invoices/9.pdf'));

        $this->expectException(InvalidArgumentException::class);

        InteraktDocumentHeader::fromContext([
            'document_header' => [
                'url' => 'https://10.0.0.8/invoice.pdf',
                'file_name' => 'INV-26.pdf',
            ],
        ]);
    }
}
