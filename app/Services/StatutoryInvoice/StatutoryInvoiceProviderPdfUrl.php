<?php

namespace App\Services\StatutoryInvoice;

use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Models\StatutoryInvoice;
use App\Services\Interakt\InteraktDocumentHeader;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Validation\ValidationException;

/**
 * Builds a short-lived HTTPS URL Interakt can fetch without a Desk session.
 *
 * The PDF stays on the private local disk. The URL contains the invoice id,
 * an expiry, and an APP_KEY signature. It does not contain the storage disk
 * or path. Laravel's signed middleware rejects missing, altered, and expired
 * signatures. The public root is config('app.url'), which must already be the
 * provider-reachable HTTPS origin.
 */
final class StatutoryInvoiceProviderPdfUrl
{
    public function __construct(
        private readonly StatutoryDocumentService $documents,
        private readonly UrlGenerator $urls,
    ) {}

    public function temporaryUrl(StatutoryInvoice $invoice): string
    {
        $invoice->loadMissing('document');
        $document = $invoice->document;
        $storagePath = (string) ($document->path ?? '');

        if ($document === null
            || $document->status !== StatutoryInvoiceDocumentStatus::Generated
            || $storagePath === ''
            || ! $this->documents->hasStoredBinary($document)) {
            throw ValidationException::withMessages([
                'whatsapp' => 'The invoice PDF is not available.',
            ]);
        }

        $root = rtrim((string) config('app.url'), '/');
        $ttlMinutes = $this->ttlMinutes();

        if (! InteraktDocumentHeader::isProviderHttpsUrl($root)) {
            throw ValidationException::withMessages([
                'whatsapp' => 'A provider-reachable HTTPS invoice URL could not be created.',
            ]);
        }

        $this->urls->forceRootUrl($root);
        $this->urls->forceScheme('https');

        try {
            $url = $this->urls->temporarySignedRoute(
                'statutory-invoices.provider-pdf',
                now()->addMinutes($ttlMinutes),
                ['invoice' => $invoice->getKey()],
            );
        } finally {
            $this->urls->forceRootUrl(null);
            $this->urls->forceScheme(null);
        }

        if (! InteraktDocumentHeader::isProviderHttpsUrl($url) || str_contains($url, $storagePath)) {
            throw ValidationException::withMessages([
                'whatsapp' => 'A provider-reachable HTTPS invoice URL could not be created.',
            ]);
        }

        return $url;
    }

    public function fileName(StatutoryInvoice $invoice): string
    {
        $fileName = trim((string) $invoice->invoice_number).'.pdf';

        if (! InteraktDocumentHeader::isSafePdfFileName($fileName)) {
            throw ValidationException::withMessages([
                'whatsapp' => 'The invoice PDF filename is not valid.',
            ]);
        }

        return $fileName;
    }

    private function ttlMinutes(): int
    {
        $ttl = (int) config('interakt.document_header_url_ttl_minutes', 10);

        return max(1, min(15, $ttl));
    }
}
