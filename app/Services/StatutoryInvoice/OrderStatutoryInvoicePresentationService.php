<?php

namespace App\Services\StatutoryInvoice;

use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OrderStatutoryInvoicePresentationService
{
    public function regenerateLinkedInvoicesWhenSerialChanges(Order $order): void
    {
        $orderId = trim((string) $order->order_id);
        $invoices = StatutoryInvoice::query()
            ->where(function ($query) use ($order, $orderId): void {
                $query->where('support_order_id', $order->id);
                if ($orderId !== '') {
                    $query->orWhere('source_order_id', $orderId)
                        ->orWhere('source_id', $orderId);
                }
            })
            ->with(['document', 'items', 'eInvoiceRecord'])
            ->get();

        foreach ($invoices as $invoice) {
            $document = $invoice->document;
            if ($document === null || $document->status !== StatutoryInvoiceDocumentStatus::Generated) {
                continue;
            }

            try {
                app(StatutoryDocumentService::class)->regeneratePresentation($invoice);
            } catch (Throwable $exception) {
                Log::debug('statutory_invoice.serial_presentation_regenerate_failed', [
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'exception' => $exception::class,
                ]);
            }
        }
    }
}