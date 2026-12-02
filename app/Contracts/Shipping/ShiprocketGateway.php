<?php

namespace App\Contracts\Shipping;

use App\Services\Shipping\Data\ShiprocketAwbResult;
use App\Services\Shipping\Data\ShiprocketCancelResult;
use App\Services\Shipping\Data\ShiprocketCourierOptionsRequest;
use App\Services\Shipping\Data\ShiprocketCourierOptionsResult;
use App\Services\Shipping\Data\ShiprocketCreateOrderRequest;
use App\Services\Shipping\Data\ShiprocketCreateOrderResult;
use App\Services\Shipping\Data\ShiprocketDocumentResult;
use App\Services\Shipping\Data\ShiprocketPickupResult;
use App\Services\Shipping\Data\ShiprocketSearchResult;
use App\Services\Shipping\Data\ShiprocketTokenResult;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\Data\ShiprocketWalletBalanceResult;

/**
 * Desk-owned Shiprocket adapter. Domain code must not call HTTP.
 * Production binds NullShiprocketGateway until a real HTTP client exists.
 */
interface ShiprocketGateway
{
    public function provider(): string;

    public function acquireToken(): ShiprocketTokenResult;

    public function createOrder(ShiprocketCreateOrderRequest $request): ShiprocketCreateOrderResult;

    public function searchOrders(string $search): ShiprocketSearchResult;

    public function listCourierOptions(ShiprocketCourierOptionsRequest $request): ShiprocketCourierOptionsResult;

    public function assignAwb(string $externalShipmentId, ?string $courierId = null): ShiprocketAwbResult;

    /**
     * Shiprocket courier change on an existing shipment (POST assign/awb with status reassign).
     */
    public function reassignCourierAwb(string $externalShipmentId, ?string $courierId = null): ShiprocketAwbResult;

    public function requestPickup(string $externalShipmentId): ShiprocketPickupResult;

    public function generateLabel(string $externalShipmentId): ShiprocketDocumentResult;

    /**
     * @param  list<string>  $externalShipmentIds
     */
    public function generateLabelBatch(array $externalShipmentIds): ShiprocketDocumentResult;

    public function generateManifest(string $externalShipmentId): ShiprocketDocumentResult;

    /**
     * @param  list<string>  $externalShipmentIds
     */
    public function generateManifestBatch(array $externalShipmentIds): ShiprocketDocumentResult;

    /**
     * Print an existing Shiprocket manifest for numeric provider order ids.
     * Must not generate a manifest or schedule a pickup.
     *
     * @param  list<int|string>  $externalOrderIds
     * @return array{manifest_url: string}
     */
    public function printManifestBatch(array $externalOrderIds): array;

    public function printInvoice(string $externalShipmentId): ShiprocketDocumentResult;

    public function trackByAwb(string $awb): ShiprocketTrackResult;

    public function trackByShipment(string $externalShipmentId, ?string $externalOrderId = null): ShiprocketTrackResult;

    public function getWalletBalance(): ShiprocketWalletBalanceResult;

    /**
     * @param  list<int|string>  $externalOrderIds
     */
    public function cancelOrders(array $externalOrderIds): ShiprocketCancelResult;
}
