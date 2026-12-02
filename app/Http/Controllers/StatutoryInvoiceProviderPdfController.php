<?php

namespace App\Http\Controllers;

use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Models\StatutoryInvoice;
use App\Services\Interakt\InteraktDocumentHeader;
use App\Services\StatutoryInvoice\StatutoryDocumentService;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unauthenticated, signature-gated PDF fetch for Interakt.
 * No Desk session is required. An invalid or expired signature never reaches this action.
 */
class StatutoryInvoiceProviderPdfController extends Controller
{
    public function __construct(
        private readonly StatutoryDocumentService $documents,
    ) {}

    public function __invoke(StatutoryInvoice $invoice): Response
    {
        $invoice->loadMissing('document');
        $document = $invoice->document;

        if ($document === null || $document->status !== StatutoryInvoiceDocumentStatus::Generated) {
            abort(404);
        }

        try {
            $binary = $this->documents->binary($document);
        } catch (RuntimeException) {
            abort(404);
        }

        $fileName = trim((string) $invoice->invoice_number).'.pdf';

        if (! InteraktDocumentHeader::isSafePdfFileName($fileName)) {
            abort(404);
        }

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
