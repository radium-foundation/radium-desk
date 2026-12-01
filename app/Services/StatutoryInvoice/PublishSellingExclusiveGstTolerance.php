<?php

namespace App\Services\StatutoryInvoice;

use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Services\StatutoryInvoice\Data\StatutoryInvoiceMintRequest;
use App\Support\BusinessOrderId;
use Illuminate\Support\Carbon;

/**
 * One-paisa exclusive GST tolerance for publish-minus-selling inclusive catalog splits.
 *
 * RB* service (radiumbox.com), rdservice.in RD* service, rdservice.in RDS369+ service,
 * and rdservice.net all send authoritative tax_total that may differ from
 * round(taxable × rate, 2) by one paisa.
 */
final class PublishSellingExclusiveGstTolerance
{
    public const RDS_SERVICE_NUMERIC_CUTOFF = 369;

    public static function forCommerceOrder(CommerceOrder $order): int
    {
        return self::allowsOnePaisa(
            $order->channel,
            $order->source_id,
            $order->ordered_at ?? $order->paid_at ?? $order->received_at,
        ) ? 1 : 0;
    }

    public static function forMintRequest(
        StatutoryInvoiceMintRequest $request,
        ?Carbon $commercialAt = null,
    ): int {
        if ($request->inclusiveHardwareGst || $request->radiumboxServicePublishSellingGst) {
            return 1;
        }

        return self::allowsOnePaisa($request->channel, $request->sourceId, $commercialAt) ? 1 : 0;
    }

    public static function allowsOnePaisa(
        StatutoryInvoiceChannel $channel,
        ?string $sourceId,
        ?Carbon $commercialAt = null,
    ): bool {
        if ($channel === StatutoryInvoiceChannel::RdServiceNet) {
            return true;
        }

        if ($channel === StatutoryInvoiceChannel::RadiumBoxCom && BusinessOrderId::isRadiumBoxService($sourceId)) {
            return true;
        }

        if ($channel === StatutoryInvoiceChannel::RdServiceIn) {
            $serviceReference = self::isRdServiceInServiceReference($sourceId);

            if ($serviceReference && $commercialAt !== null && StatutoryInvoiceScope::contains($commercialAt)) {
                return true;
            }
        }

        return false;
    }

    private static function isRdServiceInServiceReference(?string $sourceId): bool
    {
        return BusinessOrderId::isRdServiceInService($sourceId)
            || self::isRdServiceInRds369PlusService($sourceId);
    }

    /**
     * rdservice.in RDS{n} namespace from numeric cutover 369 (P-30-59).
     * RDS1–RDS368 remain outside this tolerance path (historical RadiumSign namespace).
     */
    private static function isRdServiceInRds369PlusService(?string $sourceId): bool
    {
        if (! is_string($sourceId) || trim($sourceId) === '') {
            return false;
        }

        if (preg_match('/^RDS(\d+)$/', strtoupper(trim($sourceId)), $matches) !== 1) {
            return false;
        }

        return (int) $matches[1] >= self::RDS_SERVICE_NUMERIC_CUTOFF;
    }
}
