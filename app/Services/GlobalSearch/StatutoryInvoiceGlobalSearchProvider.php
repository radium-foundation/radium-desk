<?php

namespace App\Services\GlobalSearch;

use App\Contracts\GlobalSearchProvider;
use App\Data\GlobalSearchResult;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\StatutoryInvoice\StatutoryInvoiceForIncidentResolver;
use App\Support\Finance\FinanceAccess;
use App\Support\StatutoryInvoice\StatutoryInvoiceNumber;
use Illuminate\Support\Collection;

class StatutoryInvoiceGlobalSearchProvider implements GlobalSearchProvider
{
    public function __construct(
        private readonly StatutoryInvoiceForIncidentResolver $resolver,
        private readonly ServiceCaseGlobalSearchProvider $serviceCases,
    ) {}

    public function type(): string
    {
        return 'statutory_invoice';
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    public function search(User $user, string $query): Collection
    {
        $invoices = $this->matchingInvoices($query);
        if ($invoices->isEmpty()) {
            return collect();
        }

        return $invoices
            ->map(function (StatutoryInvoice $invoice) use ($user): ?GlobalSearchResult {
                $incident = $this->resolver->viewableIncidentForInvoice($invoice, $user);
                if ($incident !== null) {
                    return $this->serviceCases->resultFor($incident, $user);
                }

                if (! FinanceAccess::allowsInvoices($user)) {
                    return null;
                }

                return $this->invoiceResult($invoice);
            })
            ->filter()
            ->values();
    }

    /**
     * Exact document numbers use the unique invoice_number index.
     * Service-order references use statutory_invoices_source_unique
     * (channel, source_type, source_id) and service_orders.order_number.
     *
     * @return Collection<int, StatutoryInvoice>
     */
    private function matchingInvoices(string $query): Collection
    {
        if (StatutoryInvoiceNumber::looksLike($query) || StatutoryInvoiceNumber::looksLikeCreditNote($query)) {
            $invoice = StatutoryInvoice::query()
                ->where('invoice_number', StatutoryInvoiceNumber::normalize($query))
                ->first();

            return $invoice instanceof StatutoryInvoice ? collect([$invoice]) : collect();
        }

        if (StatutoryInvoiceNumber::looksLikeServiceOrderReference($query)) {
            return $this->invoicesForServiceOrderReference($query);
        }

        return collect();
    }

    /**
     * @return Collection<int, StatutoryInvoice>
     */
    private function invoicesForServiceOrderReference(string $query): Collection
    {
        $reference = StatutoryInvoiceNumber::normalize($query);

        $bySource = StatutoryInvoice::query()
            ->where('channel', StatutoryInvoiceChannel::DeskService->value)
            ->where('source_type', StatutoryInvoiceSourceType::ServiceOrder->value)
            ->where('source_id', $reference)
            ->get();

        $order = ServiceOrder::query()->where('order_number', $reference)->first();
        $linked = $order?->statutory_invoice_id !== null
            ? StatutoryInvoice::query()->whereKey($order->statutory_invoice_id)->get()
            : collect();

        return $bySource
            ->concat($linked)
            ->unique(fn (StatutoryInvoice $invoice): int => $invoice->id)
            ->values();
    }

    private function invoiceResult(StatutoryInvoice $invoice): GlobalSearchResult
    {
        $url = route('finance.invoices.show', $invoice);

        return new GlobalSearchResult(
            type: 'statutory_invoice',
            entityId: $invoice->id,
            url: $url,
            payload: [
                'invoice_number' => $invoice->invoice_number,
                'document_type' => $invoice->document_type->value,
                'document_type_label' => $this->documentTypeLabel($invoice->document_type),
                'status' => $invoice->status->value,
                'status_label' => $invoice->status->label(),
                'channel' => $invoice->channel->value,
                'channel_label' => $invoice->channel->label(),
                'source_reference' => $this->sourceReference($invoice),
                'customer_name' => $invoice->buyer_name,
                'buyer_gstin' => $invoice->buyer_gstin,
                'issued_at_display' => $this->issuedAtDisplay($invoice),
                'total_formatted' => $this->formatInr($invoice->invoice_value),
                'url' => $url,
            ],
        );
    }

    private function documentTypeLabel(StatutoryInvoiceDocumentType $type): string
    {
        return match ($type) {
            StatutoryInvoiceDocumentType::TaxInvoice => 'Tax Invoice',
            StatutoryInvoiceDocumentType::CreditNote => 'Credit Note',
            StatutoryInvoiceDocumentType::DebitNote => 'Debit Note',
        };
    }

    private function sourceReference(StatutoryInvoice $invoice): ?string
    {
        $sourceOrderId = trim((string) ($invoice->source_order_id ?? ''));
        if ($sourceOrderId !== '') {
            return $sourceOrderId;
        }

        if ((string) $invoice->source_type !== StatutoryInvoiceSourceType::ServiceOrder->value) {
            return null;
        }

        $sourceId = trim((string) $invoice->source_id);

        return $sourceId !== '' ? $sourceId : null;
    }

    private function issuedAtDisplay(StatutoryInvoice $invoice): ?string
    {
        return $invoice->issued_at?->timezone('Asia/Kolkata')->format('j M Y');
    }

    private function formatInr(mixed $amount): string
    {
        $negative = (float) $amount < 0;
        $formatted = number_format(abs((float) $amount), 2, '.', '');
        [$whole, $fraction] = explode('.', $formatted);

        if (strlen($whole) > 3) {
            $lastThree = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;
            $whole = $rest.','.$lastThree;
        }

        return ($negative ? '-' : '').'₹'.$whole.'.'.$fraction;
    }
}
