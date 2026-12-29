<?php

namespace App\Services\StatutoryInvoice;

use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Jobs\AutoEmailIssuedCommerceStatutoryInvoiceJob;
use App\Models\StatutoryInvoice;
use Illuminate\Support\Facades\Log;
use Throwable;

class CommerceStatutoryInvoiceAutoEmailDispatcher
{
    public function dispatchIfEligible(StatutoryInvoice $invoice): void
    {
        try {
            if (! config('statutory_invoices.commerce_auto_email_on_issuance', false)) {
                return;
            }

            if (! $this->isEligible($invoice)) {
                return;
            }

            AutoEmailIssuedCommerceStatutoryInvoiceJob::dispatch((int) $invoice->id);
        } catch (Throwable $exception) {
            Log::warning('statutory_invoice.auto_email.dispatch_failed', [
                'invoice_id' => $invoice->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function isEligible(StatutoryInvoice $invoice): bool
    {
        $sourceType = $invoice->source_type instanceof StatutoryInvoiceSourceType
            ? $invoice->source_type
            : StatutoryInvoiceSourceType::tryFrom((string) $invoice->source_type);
        $status = $invoice->status instanceof StatutoryInvoiceStatus
            ? $invoice->status
            : StatutoryInvoiceStatus::tryFrom((string) $invoice->status);
        $documentType = $invoice->document_type instanceof StatutoryInvoiceDocumentType
            ? $invoice->document_type
            : StatutoryInvoiceDocumentType::tryFrom((string) $invoice->document_type);

        return $sourceType === StatutoryInvoiceSourceType::CommerceOrder
            && $status === StatutoryInvoiceStatus::Issued
            && $documentType === StatutoryInvoiceDocumentType::TaxInvoice;
    }
}
