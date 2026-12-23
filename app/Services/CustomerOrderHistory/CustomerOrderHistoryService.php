<?php

namespace App\Services\CustomerOrderHistory;

use App\Data\CustomerOrderHistory\CustomerOrderHistoryIdentityResolution;
use App\Enums\InventorySaleStatus;
use App\Enums\OrderStatus;
use App\Models\Incident;
use App\Models\InventorySale;
use App\Models\Order;
use App\Support\Orders\OrderCommerceDisplaySerialResolver;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Support\BusinessOrderId;
use App\Support\Orders\OrderSerialOwnership;
use Illuminate\Support\Collection;

class CustomerOrderHistoryService
{
    public function __construct(
        private readonly CustomerOrderHistoryIdentityResolver $identityResolver,
        private readonly SpokeOrderServiceValidityEvaluator $validityEvaluator,
        private readonly PriorRdCompletionReferenceService $priorRdCompletionReference,
        private readonly RadiumBoxOrderEnrichmentSyncStore $enrichmentSyncStore,
        private readonly OrderCommerceDisplaySerialResolver $displaySerialResolver,
    ) {}

    /**
     * @return array{
     *     resolved: bool,
     *     ambiguous: bool,
     *     ambiguity_reason: ?string,
     *     orders: list<array<string, mixed>>,
     *     warnings: list<array<string, mixed>>,
     *     valid_prior_rd_reference: array<string, mixed>|null,
     * }
     */
    public function historyForContext(
        ?string $phone = null,
        ?string $email = null,
        ?string $businessOrderId = null,
        ?string $serialNumber = null,
        ?int $highlightOrderDbId = null,
    ): array {
        $identity = $this->identityResolver->resolve($phone, $email, $businessOrderId, $serialNumber);

        if ($identity->ambiguous) {
            return [
                'resolved' => false,
                'ambiguous' => true,
                'ambiguity_reason' => $identity->ambiguityReason,
                'orders' => [],
                'warnings' => [[
                    'code' => 'identity_ambiguous',
                    'message' => $identity->ambiguityReason,
                ]],
                'valid_prior_rd_reference' => null,
            ];
        }

        if (! $identity->resolved) {
            return [
                'resolved' => false,
                'ambiguous' => false,
                'ambiguity_reason' => null,
                'orders' => [],
                'warnings' => [],
                'valid_prior_rd_reference' => null,
            ];
        }

        $orders = $this->ordersForIdentity($identity);
        $highlightOrder = $highlightOrderDbId !== null
            ? $orders->firstWhere('id', $highlightOrderDbId)
            : ($businessOrderId !== null ? $orders->firstWhere('order_id', strtoupper(trim($businessOrderId))) : null);

        $commerceSerials = $this->displaySerialResolver->commerceSerialsBySupportOrderIds(
            $orders->pluck('id')->all(),
        );
        $drawerIncidents = $this->latestIncidentIdsForOrders($orders->pluck('id')->all());

        $rows = [];
        $warnings = [];

        foreach ($orders as $order) {
            $row = $this->presentOrder(
                $order,
                $highlightOrderDbId,
                $commerceSerials[$order->id] ?? null,
                $drawerIncidents[$order->id] ?? null,
            );
            $rows[] = $row;

            foreach ($row['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }

        foreach ($this->posSalesForIdentity($identity) as $sale) {
            $rows[] = $this->presentPosSale($sale);
        }

        usort($rows, function (array $left, array $right): int {
            $leftTs = strtotime((string) ($left['order_date'] ?? '')) ?: 0;
            $rightTs = strtotime((string) ($right['order_date'] ?? '')) ?: 0;

            return $rightTs <=> $leftTs;
        });

        $validPriorReference = $this->priorRdCompletionReference->referenceForHighlight(
            $orders,
            $highlightOrder instanceof Order ? $highlightOrder : null,
        );

        return [
            'resolved' => true,
            'ambiguous' => false,
            'ambiguity_reason' => null,
            'orders' => $rows,
            'warnings' => $warnings,
            'valid_prior_rd_reference' => $validPriorReference,
        ];
    }

    /**
     * @return Collection<int, Order>
     */
    private function ordersForIdentity(CustomerOrderHistoryIdentityResolution $identity): Collection
    {
        $query = Order::query()->orderByDesc('created_at')->orderByDesc('id');

        $query->where(function ($builder) use ($identity): void {
            $applied = false;

            if ($identity->customerIds !== []) {
                $builder->whereIn('customer_id', $identity->customerIds);
                $applied = true;
            }

            if ($identity->phones !== []) {
                $method = $applied ? 'orWhereIn' : 'whereIn';
                $builder->{$method}('customer_phone', $identity->phones);
                $applied = true;
            }

            if ($identity->emails !== []) {
                $method = $applied ? 'orWhere' : 'where';
                $builder->{$method}(function ($emailQuery) use ($identity): void {
                    foreach ($identity->emails as $index => $email) {
                        if ($index === 0) {
                            $emailQuery->whereRaw('LOWER(TRIM(customer_email)) = ?', [$email]);
                        } else {
                            $emailQuery->orWhereRaw('LOWER(TRIM(customer_email)) = ?', [$email]);
                        }
                    }
                });
            }
        });

        return $query->with(['incidents:id,order_record_id,status'])->get()->filter(function (Order $order): bool {
            if ($order->isInquiryOrder()) {
                return false;
            }

            $parsed = BusinessOrderId::parse($order->order_id);

            if ($parsed === null) {
                return false;
            }

            return $parsed['kind'] === 'service';
        })->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOrder(
        Order $order,
        ?int $highlightOrderDbId,
        ?string $commerceSerial = null,
        ?int $drawerIncidentId = null,
    ): array {
        $parsed = BusinessOrderId::parse($order->order_id);
        $metadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $validity = $this->validityEvaluator->evaluate($order, $metadata);

        $serial = $this->displaySerialResolver->displaySerialForOrder($order, $commerceSerial);
        $rowWarnings = [];

        if ($serial === null) {
            $rowWarnings[] = [
                'code' => 'serial_missing',
                'order_id' => $order->order_id,
                'order_db_id' => $order->id,
                'message' => 'Serial number is missing on this order.',
            ];
        } else {
            $owner = OrderSerialOwnership::findOwner($serial, $order->id);
            if ($owner !== null) {
                $rowWarnings[] = [
                    'code' => 'serial_conflict',
                    'order_id' => $order->order_id,
                    'order_db_id' => $order->id,
                    'serial_number' => $serial,
                    'conflict_owner_order_id' => $owner->order_id,
                    'message' => "Serial {$serial} is already assigned to order {$owner->order_id}.",
                ];
            }
        }

        $skipped = $metadata['serial_assignment_conflict'] ?? null;
        if (is_array($skipped) && filled($skipped['owner_order_id'] ?? null)) {
            $rowWarnings[] = [
                'code' => 'enrichment_serial_skipped',
                'order_id' => $order->order_id,
                'order_db_id' => $order->id,
                'serial_number' => $skipped['serial'] ?? null,
                'conflict_owner_order_id' => $skipped['owner_order_id'],
                'message' => 'Enrichment could not assign the serial because another order owns it.',
            ];
        }

        $completionDetails = null;
        if ($validity['status'] !== 'expired') {
            $completionDetails = [
                'product_service' => $order->displayDeviceModelName(),
                'service_history' => $order->service_history,
                'serial_number' => $serial,
            ];
        }

        return [
            'kind' => 'service',
            'id' => $order->id,
            'order_id' => $order->order_id,
            'order_date' => $order->created_at?->toIso8601String(),
            'spoke' => $parsed['owner'] ?? 'unknown',
            'spoke_label' => $this->spokeLabel($parsed['owner'] ?? null),
            'channel_pill' => $this->channelPillForParsed($parsed),
            'type_badge' => $this->typeBadgeForParsed($parsed),
            'product_service' => $order->displayDeviceModelName(),
            'serial_number' => $serial,
            'drawer_incident_id' => $drawerIncidentId,
            'serial_missing' => $serial === null,
            'validity_status' => $validity['status'],
            'validity_label' => $validity['label'],
            'service_status_badge' => $this->serviceStatusBadge($order, $validity),
            'shows_shipping' => false,
            'payment_summary' => $this->deskOrderPaymentSummary($order),
            'warranty' => $validity['warranty'],
            'amc' => $validity['amc'],
            'completion_details' => $completionDetails,
            'is_highlighted' => $highlightOrderDbId !== null && (int) $highlightOrderDbId === (int) $order->id,
            'warnings' => $rowWarnings,
        ];
    }

    /**
     * @param  array{prefix:string,kind:string,owner:string,hardware:bool,id:string}|null  $parsed
     */
    private function channelPillForParsed(?array $parsed): string
    {
        if ($parsed === null) {
            return 'Desk';
        }

        if (($parsed['hardware'] ?? false) || $parsed['kind'] === 'product') {
            return 'Hardware';
        }

        return 'RD Service';
    }

    /**
     * @param  array{prefix:string,kind:string,owner:string,hardware:bool,id:string}|null  $parsed
     */
    private function typeBadgeForParsed(?array $parsed): string
    {
        if ($parsed === null) {
            return 'S';
        }

        if (($parsed['hardware'] ?? false) || $parsed['kind'] === 'product') {
            return 'P';
        }

        return 'S';
    }

    /**
     * @param  list<int>  $orderDbIds
     * @return array<int, int>
     */
    private function latestIncidentIdsForOrders(array $orderDbIds): array
    {
        if ($orderDbIds === []) {
            return [];
        }

        $rows = Incident::query()
            ->selectRaw('order_id, MAX(id) as latest_incident_id')
            ->whereIn('order_id', $orderDbIds)
            ->groupBy('order_id')
            ->pluck('latest_incident_id', 'order_id');

        $map = [];
        foreach ($rows as $orderId => $incidentId) {
            $map[(int) $orderId] = (int) $incidentId;
        }

        return $map;
    }

    /**
     * @param  array{status: string, label: string, warranty: ?string, amc: ?string, eligible_for_reference: bool}  $validity
     */
    private function serviceStatusBadge(Order $order, array $validity): string
    {
        if ($order->status === OrderStatus::Closed) {
            return 'Completed';
        }

        if ($this->serviceCaseWorkflowIsComplete($order)) {
            return 'Completed';
        }

        return match ($validity['status']) {
            'active' => 'Active',
            'expired' => 'Expired',
            default => 'Pending',
        };
    }

    private function serviceCaseWorkflowIsComplete(Order $order): bool
    {
        $incidents = $order->relationLoaded('incidents')
            ? $order->incidents
            : $order->incidents()->get(['id', 'status']);

        if ($incidents->isEmpty()) {
            return false;
        }

        return $incidents->every(fn (Incident $incident): bool => ! $incident->isActive());
    }

    private function deskOrderPaymentSummary(Order $order): ?string
    {
        $parts = [];

        $amount = $order->payment_amount;
        if ($amount !== null && (float) $amount > 0) {
            $parts[] = '₹'.number_format((float) $amount, 2);
        }

        if (filled($order->payment_method)) {
            $parts[] = (string) $order->payment_method;
        }

        return $parts !== [] ? implode(' · ', $parts) : null;
    }

    private function spokeLabel(?string $owner): string
    {
        return match ($owner) {
            'rdservice.in' => 'RD Service (rdservice.in)',
            'radiumbox.com' => 'RadiumBox (radiumbox.com)',
            'rdservice.net' => 'RD Service (rdservice.net)',
            'radiumsign.com' => 'Radium Sign',
            default => 'Unknown spoke',
        };
    }

    /**
     * @return \Illuminate\Support\Collection<int, InventorySale>
     */
    private function posSalesForIdentity(CustomerOrderHistoryIdentityResolution $identity): Collection
    {
        if ($identity->phones === [] && $identity->emails === []) {
            return collect();
        }

        return InventorySale::query()
            ->with(['customer', 'lines.product', 'serials.serial', 'statutoryInvoice', 'shiprocketShipment'])
            ->where('status', InventorySaleStatus::Completed)
            ->where(function ($builder) use ($identity): void {
                $applied = false;

                if ($identity->phones !== []) {
                    $builder->whereHas('customer', fn ($customer) => $customer->whereIn('phone', $identity->phones));
                    $applied = true;
                }

                if ($identity->emails !== []) {
                    $method = $applied ? 'orWhereHas' : 'whereHas';
                    $builder->{$method}('customer', function ($customer) use ($identity): void {
                        foreach ($identity->emails as $index => $email) {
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
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPosSale(InventorySale $sale): array
    {
        $sale->loadMissing(['lines.product', 'serials.serial', 'statutoryInvoice', 'shiprocketShipment']);

        $serials = $sale->serials
            ->map(fn ($row) => $row->serial?->serial_number)
            ->filter()
            ->values()
            ->all();

        $itemNames = $sale->lines
            ->map(fn ($line) => $line->product?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        $walletAmount = (float) ($sale->wallet_amount ?? 0);
        $paymentParts = [];
        if ($walletAmount > 0) {
            $paymentParts[] = 'Radium Money ₹'.number_format($walletAmount, 2);
        }
        if (filled($sale->payment_method)) {
            $paymentParts[] = (string) $sale->payment_method;
        }

        $shipment = $sale->shiprocketShipment;
        $shippingLabel = ($shipment !== null && filled($shipment->awb))
            ? trim(($shipment->courier_name ?: 'Shiprocket').' · AWB '.$shipment->awb)
            : 'Counter / Not shipped';

        return [
            'kind' => 'pos',
            'type_badge' => 'P',
            'drawer_incident_id' => null,
            'id' => $sale->id,
            'order_id' => $sale->sale_no,
            'order_date' => $sale->completed_at?->toIso8601String(),
            'spoke' => 'pos',
            'spoke_label' => 'POS counter',
            'channel_pill' => 'POS',
            'shows_shipping' => true,
            'product_service' => $itemNames !== '' ? $itemNames : 'POS product sale',
            'serial_number' => $serials[0] ?? null,
            'serial_numbers' => $serials,
            'serial_missing' => $serials === [],
            'validity_status' => 'not_applicable',
            'validity_label' => 'Retail sale',
            'warranty' => null,
            'amc' => null,
            'completion_details' => null,
            'is_highlighted' => false,
            'warnings' => [],
            'pos_sale_url' => route('pos.sales.show', $sale),
            'statutory_invoice_number' => $sale->statutoryInvoice?->invoice_number,
            'statutory_invoice_url' => $sale->statutoryInvoice
                ? route('pos.sales.invoice', $sale)
                : route('pos.sales.invoice', $sale),
            'total_amount' => (float) $sale->total,
            'payment_summary' => $paymentParts !== [] ? implode(' · ', $paymentParts) : '—',
            'shipping_status' => $shippingLabel,
            'wallet_amount' => $walletAmount > 0 ? $walletAmount : null,
        ];
    }
}
