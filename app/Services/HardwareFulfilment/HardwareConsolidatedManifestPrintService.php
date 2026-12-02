<?php

namespace App\Services\HardwareFulfilment;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Models\HardwareFulfilment;
use App\Models\InventoryBranch;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HardwareFulfilment\Data\HardwareBulkDownloadRow;
use App\Services\HardwareFulfilment\Data\HardwareConsolidatedManifestOutcome;
use App\Services\Shipping\ShiprocketDisabledException;
use App\Services\Shipping\ShiprocketNonRetryableException;
use App\Services\Shipping\ShiprocketRetryableException;
use App\Support\HardwareFulfilment\HardwareFulfilmentAccess;
use App\Support\Inventory\InventoryBranchScope;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Prints one official Shiprocket manifest PDF for already-manifested orders.
 * This path must not generate manifests, schedule pickups, or persist shipment state.
 */
class HardwareConsolidatedManifestPrintService
{
    private const SAFE_PRINT_FAILURE = 'Shiprocket manifest print failed.';

    private const SAFE_PDF_FAILURE = 'Manifest PDF could not be downloaded.';

    public function __construct(
        private readonly ShiprocketGateway $gateway,
        private readonly HardwareCarrierDocumentFetcher $fetcher,
    ) {}

    /**
     * @param  list<int>  $fulfilmentIds
     */
    public function print(array $fulfilmentIds, ?User $actor = null): HardwareConsolidatedManifestOutcome
    {
        $orderedIds = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $fulfilmentIds)));
        if ($orderedIds === []) {
            throw ValidationException::withMessages([
                'fulfilment_ids' => 'Select at least one hardware fulfilment.',
            ]);
        }

        $fulfilments = HardwareFulfilment::query()
            ->whereIn('id', $orderedIds)
            ->with(['shipment', 'commerceOrder'])
            ->get()
            ->keyBy('id');

        $rows = [];
        $orderIds = [];
        $seenOrderIds = [];

        foreach ($orderedIds as $id) {
            $fulfilment = $fulfilments->get($id);
            if ($fulfilment === null) {
                $rows[] = new HardwareBulkDownloadRow(
                    fulfilmentId: $id,
                    sourceId: (string) $id,
                    awb: null,
                    carrier: null,
                    shipmentStatus: null,
                    labelAvailable: false,
                    manifestAvailable: false,
                    manifestIdentity: null,
                    result: 'excluded',
                    exclusionReason: 'Fulfilment not found.',
                );

                continue;
            }

            $accessReason = $this->accessExclusionReason($fulfilment, $actor);
            if ($accessReason !== null) {
                $rows[] = $this->rowFromFulfilment(
                    $fulfilment,
                    'excluded',
                    $accessReason,
                    redact: $this->redactsDetails($accessReason),
                );

                continue;
            }

            $shipment = $this->boundShipment($fulfilment);
            if (! $this->isShiprocketBound($shipment)) {
                $rows[] = $this->rowFromFulfilment($fulfilment, 'excluded', 'No bound Shiprocket shipment.');

                continue;
            }

            $orderId = $this->numericOrderId($shipment);
            if ($orderId === null) {
                $rows[] = $this->rowFromFulfilment($fulfilment, 'excluded', 'Missing numeric provider order id.');

                continue;
            }

            if (! $this->hasManifestEvidence($shipment)) {
                $rows[] = $this->rowFromFulfilment($fulfilment, 'excluded', 'Not manifested yet.');

                continue;
            }

            if (isset($seenOrderIds[$orderId])) {
                $rows[] = $this->rowFromFulfilment(
                    $fulfilment,
                    'excluded',
                    'Duplicate provider order id already included.',
                );

                continue;
            }

            $seenOrderIds[$orderId] = true;
            $orderIds[] = $orderId;
            $rows[] = $this->rowFromFulfilment($fulfilment, 'pending');
        }

        $filename = $this->filename();

        if ($orderIds === []) {
            return new HardwareConsolidatedManifestOutcome(
                rows: $rows,
                pdfBytes: null,
                filename: $filename,
                submittedCount: 0,
                message: 'No manifested orders were eligible for consolidated print.',
            );
        }

        try {
            $printed = $this->gateway->printManifestBatch($orderIds);
        } catch (ShiprocketRetryableException|ShiprocketNonRetryableException|ShiprocketDisabledException) {
            return $this->failed($rows, $filename, count($orderIds), self::SAFE_PRINT_FAILURE);
        }

        $url = trim((string) ($printed['manifest_url'] ?? ''));
        if ($url === '') {
            return $this->failed($rows, $filename, count($orderIds), self::SAFE_PRINT_FAILURE);
        }

        $remote = $this->fetcher->fetchRemotePdf($url);
        $bytes = $remote['bytes'] ?? null;
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF')) {
            return $this->failed($rows, $filename, count($orderIds), self::SAFE_PDF_FAILURE);
        }

        $included = [];
        foreach ($rows as $row) {
            $included[] = $row->result === 'pending'
                ? $this->replaceResult($row, 'included')
                : $row;
        }

        return new HardwareConsolidatedManifestOutcome(
            rows: $included,
            pdfBytes: $bytes,
            filename: $filename,
            submittedCount: count($orderIds),
        );
    }

    /**
     * @param  list<HardwareBulkDownloadRow>  $rows
     */
    private function failed(
        array $rows,
        string $filename,
        int $submittedCount,
        string $message,
    ): HardwareConsolidatedManifestOutcome {
        $failed = [];
        foreach ($rows as $row) {
            $failed[] = $row->result === 'pending'
                ? $this->replaceResult($row, 'failed', downloadFailure: $message)
                : $row;
        }

        return new HardwareConsolidatedManifestOutcome(
            rows: $failed,
            pdfBytes: null,
            filename: $filename,
            submittedCount: $submittedCount,
            message: $message,
        );
    }

    private function replaceResult(
        HardwareBulkDownloadRow $row,
        string $result,
        ?string $downloadFailure = null,
    ): HardwareBulkDownloadRow {
        return new HardwareBulkDownloadRow(
            fulfilmentId: $row->fulfilmentId,
            sourceId: $row->sourceId,
            awb: $row->awb,
            carrier: $row->carrier,
            shipmentStatus: $row->shipmentStatus,
            labelAvailable: $row->labelAvailable,
            manifestAvailable: $row->manifestAvailable,
            manifestIdentity: $row->manifestIdentity,
            result: $result,
            exclusionReason: $row->exclusionReason,
            downloadFailure: $downloadFailure,
        );
    }

    private function rowFromFulfilment(
        HardwareFulfilment $fulfilment,
        string $result,
        ?string $exclusionReason = null,
        ?string $downloadFailure = null,
        bool $redact = false,
    ): HardwareBulkDownloadRow {
        $shipment = $redact ? null : $this->boundShipment($fulfilment);

        return new HardwareBulkDownloadRow(
            fulfilmentId: (int) $fulfilment->id,
            sourceId: $redact ? '' : (string) $fulfilment->source_id,
            awb: $redact ? null : $shipment?->awb,
            carrier: $redact ? null : ($shipment?->courier_name ?? $shipment?->provider),
            shipmentStatus: $redact ? null : ($shipment?->status?->value ?? (is_string($shipment?->status) ? $shipment->status : null)),
            labelAvailable: false,
            manifestAvailable: $redact ? false : $this->hasManifestEvidence($shipment),
            manifestIdentity: null,
            result: $result,
            exclusionReason: $exclusionReason,
            downloadFailure: $downloadFailure,
        );
    }

    private function redactsDetails(string $reason): bool
    {
        return in_array($reason, [
            'Not authorized to download fulfilment documents.',
            'Not authorized for this fulfilment branch.',
            'Hardware fulfilment branch is missing.',
        ], true);
    }

    private function accessExclusionReason(HardwareFulfilment $fulfilment, ?User $actor): ?string
    {
        if ($actor === null || ! HardwareFulfilmentAccess::allowsDocumentDownload($actor)) {
            return 'Not authorized to download fulfilment documents.';
        }

        if (HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)) {
            return 'Frozen pending hardware order.';
        }

        if (HardwareFulfilmentAccess::allows($actor) && $fulfilment->fulfilment_branch_id !== null) {
            $branch = InventoryBranch::query()->find($fulfilment->fulfilment_branch_id);
            if ($branch === null) {
                return 'Hardware fulfilment branch is missing.';
            }

            try {
                InventoryBranchScope::assertCanOperate($actor, $branch);
            } catch (HttpException) {
                return 'Not authorized for this fulfilment branch.';
            }
        }

        return null;
    }

    private function boundShipment(HardwareFulfilment $fulfilment): ?Shipment
    {
        $shipment = $fulfilment->shipment;
        if ($shipment === null && $fulfilment->shipment_id !== null) {
            $shipment = Shipment::query()->find($fulfilment->shipment_id);
        }
        if ($shipment === null) {
            $shipment = Shipment::query()->where('hardware_fulfilment_id', $fulfilment->id)->first();
        }

        return $shipment;
    }

    private function isShiprocketBound(?Shipment $shipment): bool
    {
        return $shipment !== null
            && $shipment->isBound()
            && strtolower(trim((string) $shipment->provider)) === 'shiprocket';
    }

    private function numericOrderId(?Shipment $shipment): ?int
    {
        if ($shipment === null) {
            return null;
        }

        $trimmed = trim((string) $shipment->external_order_id);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        $canonical = ltrim($trimmed, '0');
        if ($canonical === '' || strlen($canonical) > 15) {
            return null;
        }

        return (int) $canonical;
    }

    private function hasManifestEvidence(?Shipment $shipment): bool
    {
        if ($shipment === null) {
            return false;
        }

        return filled($shipment->manifest_url)
            || filled($shipment->manifest_id)
            || filled($shipment->manifest_path);
    }

    private function filename(): string
    {
        return 'shiprocket-manifest-'.now()->utc()->format('Ymd-His').'.pdf';
    }
}
