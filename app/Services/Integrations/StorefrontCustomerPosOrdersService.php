<?php

namespace App\Services\Integrations;

use App\Enums\InventorySaleStatus;
use App\Models\InventorySale;
use App\Models\InventorySaleLine;
use App\Models\InventorySaleSerial;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Services\CustomerOrderHistory\CustomerOrderHistoryIdentityResolver;
use App\Services\Pos\PosSaleStatutoryInvoiceShareService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class StorefrontCustomerPosOrdersService
{
    private const ORDER_LIMIT = 50;

    private const INVOICE_URL_TTL_MINUTES = 60;

    public function __construct(
        private readonly CustomerOrderHistoryIdentityResolver $identityResolver,
        private readonly PosSaleStatutoryInvoiceShareService $invoiceShare,
        private readonly UrlGenerator $urls,
    ) {}

    /**
     * @return array{orders: list<array<string, mixed>>}
     */
    public function listForCustomer(?string $phone, ?string $email): array
    {
        $identity = $this->identityResolver->resolve($phone, $email);

        if ($identity->ambiguous) {
            throw ValidationException::withMessages([
                'phone' => $identity->ambiguityReason ?? 'Multiple customers match this search.',
            ]);
        }

        if (! $identity->resolved || ($identity->phones === [] && $identity->emails === [])) {
            return ['orders' => []];
        }

        $sales = $this->completedSalesForIdentity($identity->phones, $identity->emails);

        return [
            'orders' => $sales->map(fn (InventorySale $sale): array => $this->presentSale($sale))->all(),
        ];
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @return Collection<int, InventorySale>
     */
    private function completedSalesForIdentity(array $phones, array $emails): Collection
    {
        if ($phones === [] && $emails === []) {
            return collect();
        }

        return InventorySale::query()
            ->with([
                'customer',
                'lines.product',
                'serials.serial',
                'statutoryInvoice',
                'shiprocketShipment',
            ])
            ->where('status', InventorySaleStatus::Completed)
            ->where(function ($builder) use ($phones, $emails): void {
                $applied = false;

                if ($phones !== []) {
                    $builder->whereHas('customer', fn ($customer) => $customer->whereIn('phone', $phones));
                    $applied = true;
                }

                if ($emails !== []) {
                    $method = $applied ? 'orWhereHas' : 'whereHas';
                    $builder->{$method}('customer', function ($customer) use ($emails): void {
                        foreach ($emails as $index => $email) {
                            if ($index === 0) {
                                $customer->whereRaw('LOWER(TRIM(email)) = ?', [$email]);
                            } else {
                                $customer->orWhereRaw('LOWER(TRIM(email)) = ?', [$email]);
                            }
                        }
                    });
                }
            })
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit(self::ORDER_LIMIT)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSale(InventorySale $sale): array
    {
        $completedAt = $sale->completed_at;

        return [
            'order_number' => $sale->sale_no,
            'order_date' => $completedAt?->toIso8601String(),
            'order_date_display' => $this->displayDate($completedAt),
            'order_type' => 'pos_counter',
            'order_type_label' => 'Direct / Counter Order',
            'status' => 'Completed',
            'total_amount' => (float) $sale->total,
            'subtotal' => (float) $sale->subtotal,
            'tax_amount' => (float) $sale->tax,
            'currency' => 'INR',
            'payment_summary' => $this->paymentSummary($sale),
            'items' => $this->presentItems($sale),
            'invoice' => $this->presentInvoice($sale),
            'shipping' => $this->presentShipping($sale->shiprocketShipment),
        ];
    }

    private function displayDate(?CarbonInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        return $at->timezone('Asia/Kolkata')->format('j M Y');
    }

    /**
     * @return list<array{method: string, amount: float|null}>
     */
    private function paymentSummary(InventorySale $sale): array
    {
        $lines = [];
        $walletAmount = (float) ($sale->wallet_amount ?? 0);

        if ($walletAmount > 0) {
            $lines[] = [
                'method' => 'Radium Money',
                'amount' => $walletAmount,
            ];
        }

        if (filled($sale->payment_method)) {
            $method = (string) $sale->payment_method;
            $isWalletMethod = strcasecmp($method, 'Radium Money') === 0
                || strcasecmp($method, 'radium_money') === 0;

            if (! $isWalletMethod || $walletAmount <= 0) {
                $remainder = max(0, round((float) $sale->total - $walletAmount, 2));
                $lines[] = [
                    'method' => $method,
                    'amount' => $remainder > 0 ? $remainder : null,
                ];
            }
        }

        if ($lines === []) {
            $lines[] = [
                'method' => '—',
                'amount' => null,
            ];
        }

        return $lines;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function presentItems(InventorySale $sale): array
    {
        $serialsByLine = $sale->serials
            ->groupBy(fn (InventorySaleSerial $row): int => (int) $row->sale_line_id);

        return $sale->lines
            ->map(function (InventorySaleLine $line) use ($serialsByLine): array {
                $lineSerials = $serialsByLine->get($line->id, collect())
                    ->map(fn (InventorySaleSerial $row) => $row->serial?->serial_number)
                    ->filter()
                    ->values()
                    ->all();

                return [
                    'product_name' => (string) ($line->product?->name ?? ''),
                    'sku' => (string) ($line->product?->sku ?? ''),
                    'qty' => (int) $line->qty,
                    'line_total' => (float) $line->line_total,
                    'serials' => $lineSerials,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{invoice_number: string, pdf_url: string}|null
     */
    private function presentInvoice(InventorySale $sale): ?array
    {
        $invoice = $sale->statutoryInvoice;
        if (! $invoice instanceof StatutoryInvoice) {
            return null;
        }

        return [
            'invoice_number' => (string) $invoice->invoice_number,
            'pdf_url' => $this->temporaryInvoicePdfUrl($sale, $invoice),
        ];
    }

    public function temporaryInvoicePdfUrl(InventorySale $sale, StatutoryInvoice $invoice): string
    {
        return $this->urls->temporarySignedRoute(
            'api.integrations.v1.storefront-pos-sales.statutory-invoice-pdf',
            now()->addMinutes(self::INVOICE_URL_TTL_MINUTES),
            ['sale' => $sale->getKey()],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentShipping(?Shipment $shipment): ?array
    {
        if ($shipment === null) {
            return null;
        }

        $status = filled($shipment->provider_track_status)
            ? (string) $shipment->provider_track_status
            : (filled($shipment->awb) ? 'Dispatched' : 'Processing');

        $trackedAt = $shipment->provider_tracked_at ?? $shipment->last_scan_at ?? $shipment->dispatched_at;

        return [
            'status' => $status,
            'courier_name' => filled($shipment->courier_name) ? (string) $shipment->courier_name : null,
            'awb' => filled($shipment->awb) ? (string) $shipment->awb : null,
            'tracking_url' => filled($shipment->tracking_url) ? (string) $shipment->tracking_url : null,
            'last_tracked_at' => $trackedAt?->toIso8601String(),
        ];
    }

    public function pdfBinaryForCompletedSale(InventorySale $sale): string
    {
        abort_unless($sale->status === InventorySaleStatus::Completed, 404);

        $invoice = $sale->statutoryInvoice;
        abort_if($invoice === null, 404);

        return $this->invoiceShare->pdfBinary($invoice);
    }
}
