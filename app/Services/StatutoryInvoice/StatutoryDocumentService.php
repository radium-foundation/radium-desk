<?php

namespace App\Services\StatutoryInvoice;

use App\Enums\EInvoiceRecordStatus;
use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\InventorySale;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceItem;
use App\Models\StatutoryInvoiceDocument;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use App\Services\StatutoryInvoice\Data\StatutoryInvoicePaymentSummary;
use App\Services\StatutoryInvoice\Data\StatutoryInvoicePdfPayload;
use App\Support\StatutoryInvoice\StatutoryBillingStructured;
use Illuminate\Support\Facades\Storage;
use Throwable;

class StatutoryDocumentService
{
    public function __construct(
        private readonly SimplePdfRenderer $renderer,
        private readonly StatutorySellerIdentity $seller,
        private readonly HardwareFulfilmentWorkflowService $hardwareWorkflow,
        private readonly StatutoryInvoicePdfPresentationValidator $presentationValidator,
        private readonly StatutoryInvoicePaymentReadService $paymentEvidence,
        private readonly StatutoryInvoiceB2cFooterRemarkResolver $b2cFooterRemark,
    ) {}

    public function generate(StatutoryInvoice $invoice): StatutoryInvoiceDocument
    {
        $invoice->loadMissing(['items', 'eInvoiceRecord']);
        $document = StatutoryInvoiceDocument::query()->firstOrNew(['invoice_id' => $invoice->id]);
        if ($this->hasImmutableGeneratedDocument($document)) {
            return $document;
        }

        return $this->writeGeneratedDocument($invoice, $document);
    }

    /**
     * Rewrite the statutory PDF only after a newly issued IRN. Does not
     * bulk-regenerate historical invoices.
     */
    public function finalizeAfterIrn(StatutoryInvoice $invoice): ?StatutoryInvoiceDocument
    {
        $invoice->loadMissing(['items', 'eInvoiceRecord']);
        if ($this->issuedIrn($invoice) === null) {
            return $invoice->document;
        }

        $document = StatutoryInvoiceDocument::query()->firstOrNew(['invoice_id' => $invoice->id]);

        return $this->writeGeneratedDocument($invoice, $document);
    }

    /**
     * Presentation-only rewrite from stored invoice/IRN/serials. Does not mint,
     * recompute tax, or change invoice identity.
     */
    public function regeneratePresentation(StatutoryInvoice $invoice): StatutoryInvoiceDocument
    {
        $invoice->loadMissing(['items', 'eInvoiceRecord']);
        $document = StatutoryInvoiceDocument::query()->firstOrNew(['invoice_id' => $invoice->id]);

        return $this->writeGeneratedDocument($invoice, $document);
    }

    /**
     * Production serial-correction callers still invoke this name. Same
     * presentation rewrite as regeneratePresentation(); does not change
     * invoice identity, tax, or serial allocation.
     */
    public function regenerateForHardwareSerialCorrection(StatutoryInvoice $invoice): StatutoryInvoiceDocument
    {
        return $this->regeneratePresentation($invoice);
    }

    private function writeGeneratedDocument(
        StatutoryInvoice $invoice,
        StatutoryInvoiceDocument $document,
    ): StatutoryInvoiceDocument {
        $document->attempts = (int) $document->attempts + 1;

        try {
            $binary = $this->renderer->render($this->payloadFromInvoice($invoice));
            $this->presentationValidator->validate($invoice, $binary);
            $path = 'statutory-invoices/'.$invoice->id.'.pdf';
            Storage::disk('local')->put($path, $binary);

            $document->fill([
                'status' => StatutoryInvoiceDocumentStatus::Generated,
                'disk' => 'local',
                'path' => $path,
                'content_type' => 'application/pdf',
                'checksum' => hash('sha256', $binary),
                'last_error' => null,
                'generated_at' => now(),
            ]);
            $document->save();

            return $document;
        } catch (Throwable $exception) {
            $document->fill([
                'status' => StatutoryInvoiceDocumentStatus::Failed,
                'last_error' => $exception->getMessage(),
            ]);
            $document->save();

            throw $exception;
        }
    }

    public function hasStoredBinary(StatutoryInvoiceDocument $document): bool
    {
        return $this->hasImmutableGeneratedDocument($document);
    }

    public function binary(StatutoryInvoiceDocument $document): string
    {
        $disk = $document->disk ?: 'local';
        $path = (string) $document->path;
        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
            throw new \RuntimeException('The statutory PDF is not available.');
        }

        return (string) Storage::disk($disk)->get($path);
    }

    private function hasImmutableGeneratedDocument(StatutoryInvoiceDocument $document): bool
    {
        if (! $document->exists || $document->status !== StatutoryInvoiceDocumentStatus::Generated) {
            return false;
        }

        $path = (string) $document->path;
        $disk = $document->disk ?: 'local';

        return $path !== '' && Storage::disk($disk)->exists($path);
    }

    private function payloadFromInvoice(StatutoryInvoice $invoice): StatutoryInvoicePdfPayload
    {
        $deskOrder = $this->resolveDeskOrderForRdSerialPresentation($invoice);
        $commercialAt = $invoice->issued_at;

        $lines = [];
        foreach ($invoice->items as $line) {
            $description = $this->presentLineDescriptionForPdf($invoice, $line, $deskOrder, $commercialAt);
            $lines[] = [
                'description' => $description,
                'hsnSac' => (string) ($line->hsn_sac ?: ''),
                'qty' => (int) $line->qty,
                'unitPrice' => $this->formatMoney($line->unit_price),
                'taxableValue' => $this->formatMoney($line->taxable_value),
                'gstPercentage' => $this->formatRate($line->gst_percentage),
                'cgst' => $this->formatTaxComponent($line->cgst),
                'sgst' => $this->formatTaxComponent($line->sgst),
                'igst' => $this->formatTaxComponent($line->igst),
                'taxTotal' => $this->formatMoney($line->tax_total),
                'lineTotal' => $this->formatMoney($line->line_total),
                'uqc' => $this->nullableString($line->getAttribute('uqc')),
            ];
        }

        $profile = $this->seller->tryForLocation($this->seller->locationForInvoice($invoice));
        $fulfilment = HardwareFulfilment::query()
            ->where('statutory_invoice_id', $invoice->id)
            ->first();
        $serialGroups = $this->serialGroupsForInvoice($invoice, $fulfilment);
        $serials = $this->flattenSerialGroups($serialGroups);
        $commerce = $this->commercePresentation($invoice);
        $paymentSummary = $this->paymentEvidence->summary($invoice);

        return new StatutoryInvoicePdfPayload(
            invoiceNumber: (string) $invoice->invoice_number,
            issuedAt: optional($invoice->issued_at)?->toDateTimeString() ?? '',
            sellerLegalName: (string) ($invoice->seller_name ?: $this->seller->legalName() ?: ''),
            sellerGstin: (string) ($invoice->seller_gstin ?: $profile?->gstin ?: ''),
            sellerAddress: $profile?->address ?? '',
            sellerState: $profile?->state ?? '',
            buyerName: (string) ($invoice->buyer_name ?: 'Customer'),
            buyerGstin: $invoice->buyer_gstin,
            billingAddress: $invoice->billing_address,
            placeOfSupply: (string) ($invoice->place_of_supply_state ?: ''),
            lines: $lines,
            taxableValue: $this->formatMoney($invoice->taxable_value),
            gstRate: $this->headerGstRate($invoice),
            taxTotal: $this->formatMoney($invoice->tax_total),
            cgst: $this->formatTaxComponent($invoice->cgst),
            sgst: $this->formatTaxComponent($invoice->sgst),
            igst: $this->formatTaxComponent($invoice->igst),
            invoiceValue: $this->formatMoney($invoice->invoice_value),
            serialNumbers: $serials,
            serialGroups: $serialGroups,
            channel: $invoice->channel->value,
            sourceId: $invoice->source_id,
            fulfilmentId: $fulfilment?->id,
            irn: $this->issuedIrn($invoice),
            ackNo: $this->issuedAckNo($invoice),
            ackDate: $this->issuedAckDate($invoice),
            shippingAddress: $commerce['shipping'],
            paymentMethod: $this->paymentMethodForPayload($invoice, $paymentSummary),
            paymentStatus: $this->paymentStatusForPayload($paymentSummary),
            signedQr: $this->issuedSignedQr($invoice),
            sellerEmail: $this->nullableString(config('statutory_invoices.contact_email')),
            sellerPhone: $this->nullableString(config('statutory_invoices.contact_phone')),
            buyerPhone: $this->nullableString($invoice->buyer_phone),
            buyerEmail: $commerce['email'],
            discount: $this->optionalMoney($invoice->discount),
            rounding: $this->optionalMoney($invoice->rounding),
            paymentReference: $this->paymentReferenceForPayload($invoice, $paymentSummary),
            orderId: $this->nullableString($invoice->source_order_id) ?? $this->nullableString($invoice->source_id),
            billingLocalityLine: StatutoryBillingStructured::pdfLocalityLine(
                $invoice->billing_address_structured,
                $invoice->billing_address,
            ),
            footerRemark: $this->b2cFooterRemark->forInvoice($invoice),
        );
    }

    /**
     * @return array{shipping: ?string, email: ?string}
     */
    private function presentLineDescriptionForPdf(
        StatutoryInvoice $invoice,
        StatutoryInvoiceItem $line,
        ?Order $deskOrder,
        mixed $commercialAt,
    ): string {
        $description = (string) $line->description;
        if (! $this->lineQualifiesForRdSerialPresentation($invoice, $line)
            && ! RdServiceStatutoryDisplayName::matchesDescription($description)) {
            return $description;
        }

        $description = RdServiceStatutoryDisplayName::normalizeInvoiceDescription(
            $description,
            $commercialAt instanceof \Illuminate\Support\Carbon ? $commercialAt : null,
        );

        if ($this->lineQualifiesForRdSerialPresentation($invoice, $line)) {
            return RdServiceStatutoryDisplayName::applyDeskOrderSerial(
                $description,
                filled($deskOrder?->serial_number) ? (string) $deskOrder->serial_number : null,
            );
        }

        return RdServiceStatutoryDisplayName::stripEmptySerialPlaceholder($description);
    }

    private function lineQualifiesForRdSerialPresentation(StatutoryInvoice $invoice, StatutoryInvoiceItem $line): bool
    {
        if (trim((string) ($line->hsn_sac ?? '')) === '998313') {
            return true;
        }

        return in_array($invoice->channel, [
            StatutoryInvoiceChannel::RdServiceIn,
            StatutoryInvoiceChannel::RdServiceNet,
            StatutoryInvoiceChannel::DeskService,
        ], true);
    }

    private function resolveDeskOrderForRdSerialPresentation(StatutoryInvoice $invoice): ?Order
    {
        if (filled($invoice->support_order_id)) {
            $bySupport = Order::query()->find((int) $invoice->support_order_id);
            if ($bySupport instanceof Order) {
                return $bySupport;
            }
        }

        $sourceId = trim((string) ($invoice->source_order_id ?: $invoice->source_id));

        return $sourceId !== ''
            ? Order::query()->where('order_id', $sourceId)->first()
            : null;
    }

    private function commercePresentation(StatutoryInvoice $invoice): array
    {
        if ((string) $invoice->source_type !== StatutoryInvoiceSourceType::CommerceOrder->value) {
            return ['shipping' => null, 'email' => null];
        }

        $order = CommerceOrder::query()
            ->where('channel', $invoice->channel)
            ->where('source_id', $invoice->source_id)
            ->first(['shipping_address', 'customer_email']);

        return [
            'shipping' => $this->nullableString($order?->shipping_address),
            'email' => $this->nullableString($order?->customer_email),
        ];
    }

    private function paymentMethodFor(StatutoryInvoice $invoice): ?string
    {
        $method = trim((string) ($invoice->payment_method ?? ''));

        return $method !== '' ? $method : null;
    }

    private function paymentStatusForPayload(StatutoryInvoicePaymentSummary $summary): ?string
    {
        return $summary->status->pdfLabel();
    }

    private function paymentMethodForPayload(
        StatutoryInvoice $invoice,
        StatutoryInvoicePaymentSummary $summary,
    ): ?string {
        if ($summary->allocationBacked) {
            if ($summary->latestPaymentMethod !== null) {
                return $summary->latestPaymentMethod;
            }

            return $summary->posTenderMethod;
        }

        return $this->paymentMethodFor($invoice);
    }

    private function paymentReferenceForPayload(
        StatutoryInvoice $invoice,
        StatutoryInvoicePaymentSummary $summary,
    ): ?string {
        if ($summary->allocationBacked && $summary->latestReference !== null) {
            return $summary->latestReference;
        }

        return $this->nullableString($invoice->payment_reference);
    }

    private function issuedSignedQr(StatutoryInvoice $invoice): ?string
    {
        if ($this->issuedIrn($invoice) === null) {
            return null;
        }

        $qr = trim((string) ($invoice->eInvoiceRecord?->signed_qr ?? ''));

        return $qr !== '' ? $qr : null;
    }

    private function issuedIrn(StatutoryInvoice $invoice): ?string
    {
        $record = $invoice->eInvoiceRecord;
        if ($record === null || $record->status !== EInvoiceRecordStatus::Submitted->value) {
            return null;
        }

        $irn = trim((string) $record->irn);

        return $irn !== '' ? $irn : null;
    }

    private function issuedAckNo(StatutoryInvoice $invoice): ?string
    {
        if ($this->issuedIrn($invoice) === null) {
            return null;
        }

        $ack = trim((string) ($invoice->eInvoiceRecord?->ack_no ?? ''));

        return $ack !== '' ? $ack : null;
    }

    private function issuedAckDate(StatutoryInvoice $invoice): ?string
    {
        if ($this->issuedIrn($invoice) === null) {
            return null;
        }

        $date = $invoice->eInvoiceRecord?->ack_date;
        if ($date === null) {
            return null;
        }

        return $date->timezone((string) config('app.timezone'))->format('d M Y H:i');
    }

    /**
     * Presentation-only serial groups from invoice-line allocation. Does not rewrite stored lines.
     *
     * @return list<array{label: string, serials: list<string>}>
     */
    private function serialGroupsForInvoice(StatutoryInvoice $invoice, ?HardwareFulfilment $fulfilment): array
    {
        if ($fulfilment !== null) {
            $locked = $fulfilment->metadata['invoice_serials'] ?? null;
            if (is_array($locked) && $locked !== []) {
                $serials = array_values(array_map(static fn (mixed $serial): string => (string) $serial, $locked));
            } else {
                $serials = $this->hardwareWorkflow->allocatedSerialNumbers($fulfilment);
            }

            if ($serials === []) {
                return [];
            }

            $label = trim((string) ($invoice->items->first()?->description ?? ''));
            if ($label === '') {
                $label = 'Serial Numbers';
            }

            return [['label' => $label, 'serials' => $serials]];
        }

        if ($invoice->inventory_sale_id === null) {
            return [];
        }

        $sale = InventorySale::query()
            ->with(['lines.serials.serial', 'lines.product', 'lines.variant', 'serials.serial'])
            ->find($invoice->inventory_sale_id);
        if ($sale === null) {
            return [];
        }

        $groups = [];
        foreach ($sale->lines as $line) {
            $serials = [];
            foreach ($line->serials as $assignment) {
                $value = trim((string) ($assignment->serial?->serial_number ?? ''));
                if ($value !== '') {
                    $serials[] = $value;
                }
            }

            if ($serials === []) {
                continue;
            }

            $groups[] = [
                'label' => $line->catalogLabel(),
                'serials' => $serials,
            ];
        }

        if ($groups !== []) {
            return $groups;
        }

        $fallback = [];
        foreach ($sale->serials as $assignment) {
            $value = trim((string) ($assignment->serial?->serial_number ?? ''));
            if ($value !== '') {
                $fallback[] = $value;
            }
        }

        if ($fallback === []) {
            return [];
        }

        $label = trim((string) ($invoice->items->first()?->description ?? ''));
        if ($label === '') {
            $label = 'Serial Numbers';
        }

        return [['label' => $label, 'serials' => $fallback]];
    }

    /**
     * @param  list<array{label: string, serials: list<string>}>  $groups
     * @return list<string>
     */
    private function flattenSerialGroups(array $groups): array
    {
        $out = [];
        foreach ($groups as $group) {
            foreach ($group['serials'] as $serial) {
                $value = trim((string) $serial);
                if ($value !== '') {
                    $out[] = $value;
                }
            }
        }

        return $out;
    }

    private function headerGstRate(StatutoryInvoice $invoice): string
    {
        $rates = $invoice->items
            ->pluck('gst_percentage')
            ->filter(static fn ($rate): bool => $rate !== null)
            ->map(static fn ($rate): string => number_format((float) $rate, 2, '.', ''))
            ->unique()
            ->values();

        if ($rates->count() === 1) {
            return $rates[0].'%';
        }

        return $rates->isEmpty() ? 'not recorded' : 'see lines';
    }

    private function formatTaxComponent(mixed $value): string
    {
        if ($value === null) {
            return 'not recorded';
        }

        return $this->formatMoney($value);
    }

    private function formatRate(mixed $value): string
    {
        if ($value === null) {
            return 'not recorded';
        }

        return number_format((float) $value, 2, '.', '').'%';
    }

    private function optionalMoney(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $amount = (float) $value;
        if (abs($amount) < 0.005) {
            return null;
        }

        return $this->formatMoney($value);
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function formatMoney(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
