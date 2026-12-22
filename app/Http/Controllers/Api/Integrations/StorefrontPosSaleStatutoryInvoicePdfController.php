<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\InventorySale;
use App\Services\Integrations\StorefrontCustomerPosOrdersService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Short-lived signed URL target for storefront customers downloading their POS GST invoice PDF.
 */
final class StorefrontPosSaleStatutoryInvoicePdfController extends Controller
{
    public function __invoke(InventorySale $sale, StorefrontCustomerPosOrdersService $orders): Response
    {
        $invoice = $sale->statutoryInvoice;
        abort_if($invoice === null, 404);

        $binary = $orders->pdfBinaryForCompletedSale($sale);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$invoice->invoice_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
