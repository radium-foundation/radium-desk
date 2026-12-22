<?php

namespace App\Services\Pos;

use App\Models\InventorySale;
use App\Models\Shipment;
use App\Services\Shipping\Data\ShiprocketCreateOrderRequest;
use App\Support\StatutoryInvoice\StatutoryBillingStructured;

final class PosSaleShiprocketMapper
{
    /**
     * @param  array{name: string, phone: string, email: string, line1: string, line2: string, city: string, state: string, pincode: string, country: string}  $shipping
     * @param  array{weight: float, length: float, breadth: float, height: float}  $parcel
     */
    public function mapCreateRequest(
        Shipment $shipment,
        InventorySale $sale,
        array $shipping,
        array $parcel,
        string $pickupLocation,
    ): ShiprocketCreateOrderRequest {
        $sale->loadMissing(['lines.product', 'statutoryInvoice']);

        $items = [];
        $subTotal = 0.0;

        foreach ($sale->lines as $line) {
            $qty = max(1, (int) $line->qty);
            $unit = round(((float) $line->line_total) / $qty, 2);
            $subTotal += (float) $line->line_total;
            $items[] = [
                'name' => trim((string) ($line->product?->name ?? 'POS item')).' ['.$sale->sale_no.']',
                'sku' => (string) ($line->product?->sku ?? 'POS'),
                'units' => $qty,
                'selling_price' => $unit,
                'tax' => $line->gst_percentage !== null ? (float) $line->gst_percentage : null,
            ];
        }

        $channelId = trim((string) config('shipping.channel_id', ''));
        $invoiceNumber = $sale->statutoryInvoice?->invoice_number ?? $sale->invoice_number;

        return new ShiprocketCreateOrderRequest(
            merchantOrderId: $shipment->shipment_no,
            localShipmentId: (int) $shipment->id,
            correlationId: (string) $shipment->correlation_id,
            items: $items,
            orderDate: optional($sale->completed_at)?->format('Y-m-d H:i') ?? now()->format('Y-m-d H:i'),
            pickupLocation: $pickupLocation,
            billingCustomerName: $shipping['name'],
            billingAddress: $shipping['line1'],
            billingCity: $shipping['city'],
            billingPincode: $shipping['pincode'],
            billingState: $shipping['state'],
            billingCountry: $shipping['country'],
            billingEmail: $shipping['email'],
            billingPhone: $shipping['phone'],
            shippingIsBilling: true,
            paymentMethod: 'Prepaid',
            subTotal: (string) round($subTotal, 2),
            length: $parcel['length'],
            breadth: $parcel['breadth'],
            height: $parcel['height'],
            weight: $parcel['weight'],
            billingAddress2: $shipping['line2'] !== '' ? $shipping['line2'] : null,
            channelId: $channelId !== '' ? $channelId : null,
            customerGstin: $sale->buyer_gstin,
        );
    }

    /**
     * @return array{name: string, phone: string, email: string, line1: string, line2: string, city: string, state: string, pincode: string, country: string}
     */
    public function resolveShippingAddress(InventorySale $sale, array $overrides = []): array
    {
        $sale->loadMissing('customer');
        $structured = StatutoryBillingStructured::fromStored($sale->billing_address_structured);

        $line1 = trim((string) ($overrides['shipping_address'] ?? $structured['line1'] ?? $sale->billing_address ?? ''));
        $city = trim((string) ($overrides['shipping_city'] ?? $structured['city'] ?? ''));
        $state = trim((string) ($overrides['shipping_state'] ?? $structured['state'] ?? $sale->place_of_supply_state ?? ''));
        $pincode = preg_replace('/\D+/', '', (string) ($overrides['shipping_pincode'] ?? $structured['pincode'] ?? '')) ?? '';

        return [
            'name' => trim((string) ($overrides['shipping_name'] ?? $sale->displayBuyerName())),
            'phone' => trim((string) ($overrides['shipping_phone'] ?? $sale->customer?->phone ?? '')),
            'email' => trim((string) ($overrides['shipping_email'] ?? $sale->customer?->email ?? '')),
            'line1' => $line1,
            'line2' => trim((string) ($structured['line2'] ?? '')),
            'city' => $city,
            'state' => $state,
            'pincode' => $pincode,
            'country' => 'India',
        ];
    }

    /**
     * @return array{weight: float, length: float, breadth: float, height: float}
     */
    public function defaultParcel(array $overrides = []): array
    {
        return [
            'length' => max(1.0, (float) ($overrides['length'] ?? 20.0)),
            'breadth' => max(1.0, (float) ($overrides['breadth'] ?? 15.0)),
            'height' => max(1.0, (float) ($overrides['height'] ?? 10.0)),
            'weight' => max(0.1, (float) ($overrides['weight'] ?? 0.5)),
        ];
    }
}