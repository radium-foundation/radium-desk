<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Services\ChannelIngest\Data\ChannelOrderIngestRequest;
use App\Services\ChannelIngest\Data\ChannelOrderLineDraft;
use App\Support\BusinessOrderId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

final class HardwareFulfilmentEligibility
{
    public const PHYSICAL_LINE_KIND = 'physical_merchandise';

    public const SOURCE_PREFIX = 'RDE';

    /** @var list<string> */
    public const HARDWARE_SOURCE_PREFIXES = ['RDE', 'RBP', 'RNP'];

    public const RIN_SOURCE_PREFIX = 'RIN';

    public const RDP_SOURCE_PREFIX = 'RDP';

    public const RNP_SOURCE_PREFIX = 'RNP';

    public const CUTOFF_IST = '2026-09-05 00:00:00';

    public const CUTOFF_TIMEZONE = 'Asia/Kolkata';

    /**
     * Owner-frozen pending hardware orders. P2 must not open or advance them.
     *
     * @var list<string>
     */
    public const FROZEN_SOURCE_IDS = [
        'RDE318360',
        'RDE318367',
        'RDE318378',
        'RDE318379',
        'RDE318382',
        'RDE318388',
        'RDE318391',
    ];

    /**
     * Owner-HOLD source ids. Isolated fulfilment must refuse these.
     *
     * @var list<string>
     */
    public const HOLD_SOURCE_IDS = [
        'RDE318438',
        'RDE255714',
        'RDE313554',
    ];

    /**
     * First real candidate later. Isolated fulfilment must not process it yet.
     *
     * @var list<string>
     */
    public const BLOCKED_UNTIL_AUTHORIZED_SOURCE_IDS = [
        'RDE318400',
    ];

    public static function shouldOpenRecord(ChannelOrderIngestRequest $request, ?CommerceOrder $commerceOrder = null): bool
    {
        if ($request->sourceType !== StatutoryInvoiceSourceType::CommerceOrder) {
            return false;
        }

        if (self::isFrozenSourceId($request->sourceId)) {
            return false;
        }

        if (self::metadataShowsCancelled($request->metadata)) {
            return false;
        }

        if (self::isRdServiceInHardwareRequest($request)) {
            return self::hasPhysicalLine($request);
        }

        if (self::isRdServiceNetHardwareRequest($request)) {
            if (strtolower(trim($request->paymentStatus)) !== 'paid') {
                return false;
            }

            return self::hasPhysicalLine($request);
        }

        $parsed = BusinessOrderId::parse($request->sourceId);
        if ($parsed !== null && $parsed['hardware'] === false) {
            return false;
        }

        if ($parsed !== null && $parsed['prefix'] === 'RBP') {
            if (strtolower(trim($request->paymentStatus)) !== 'paid') {
                return false;
            }
        }

        if ($request->channel !== StatutoryInvoiceChannel::RadiumBoxCom) {
            return false;
        }

        if (! self::isRadiumBoxHardwareSourceId($request->sourceId)) {
            return false;
        }

        if (! self::radiumBoxBusinessOrderIsOnOrAfterCutoff($request, $commerceOrder)) {
            return false;
        }

        return self::hasPhysicalLine($request);
    }

    /**
     * RadiumBox RDE/RBP handoffs use the commercial order date, not created_at.
     * A legacy pre-2026-09-05 order must not open a stray ingested fulfilment.
     * When no business date is present, other gates still decide eligibility.
     */
    private static function radiumBoxBusinessOrderIsOnOrAfterCutoff(
        ChannelOrderIngestRequest $request,
        ?CommerceOrder $commerceOrder,
    ): bool {
        $order = $commerceOrder ?? self::matchingCommerceOrder($request);
        if ($order?->ordered_at !== null && ! self::isOnOrAfterCutoff($order->ordered_at)) {
            return false;
        }

        $raw = trim((string) ($request->orderedAt ?? ''));
        if ($raw === '') {
            return true;
        }

        try {
            return self::isOnOrAfterCutoff(Carbon::parse($raw));
        } catch (Throwable) {
            return false;
        }
    }

    private static function matchingCommerceOrder(ChannelOrderIngestRequest $request): ?CommerceOrder
    {
        try {
            if (! Schema::hasTable('commerce_orders')) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return CommerceOrder::query()
            ->where('channel', $request->channel->value)
            ->where('source_type', $request->sourceType->value)
            ->where('source_id', $request->sourceId)
            ->first();
    }

    public static function isRinHardwareRequest(ChannelOrderIngestRequest $request): bool
    {
        return self::isRdServiceInHardwareRequest($request);
    }

    public static function isRdServiceInHardwareRequest(ChannelOrderIngestRequest $request): bool
    {
        if ($request->channel !== StatutoryInvoiceChannel::RdServiceIn) {
            return false;
        }

        if (! self::looksLikeRdServiceInHardwareSourceId($request->sourceId)) {
            return false;
        }

        $type = strtolower(trim((string) ($request->metadata['source_order_type'] ?? '')));

        return $type === 'hardware_direct_buy';
    }

    public static function looksLikeRinSourceId(string $sourceId): bool
    {
        return (bool) preg_match('/^RIN\d+$/i', trim($sourceId));
    }

    public static function looksLikeRdServiceInHardwareSourceId(string $sourceId): bool
    {
        $parsed = BusinessOrderId::parse($sourceId);
        if ($parsed !== null) {
            return $parsed['hardware'] === true && $parsed['owner'] === 'rdservice.in';
        }

        $normalized = strtoupper(trim($sourceId));

        return self::looksLikeRinSourceId($normalized)
            || (bool) preg_match('/^RDP\d+$/i', $normalized);
    }

    public static function hasPhysicalLine(ChannelOrderIngestRequest $request): bool
    {
        foreach ($request->lines as $line) {
            if (self::isPhysicalLine($line)) {
                return true;
            }
        }

        return false;
    }

    public static function isPhysicalLine(ChannelOrderLineDraft $line): bool
    {
        if ($line->shippingLineKind === self::PHYSICAL_LINE_KIND) {
            return true;
        }

        return $line->modelId !== null;
    }

    public static function isPhysicalCommerceItem(CommerceOrderItem $item): bool
    {
        if ($item->shipping_line_kind === self::PHYSICAL_LINE_KIND) {
            return true;
        }

        return $item->model_id !== null;
    }

    public static function looksLikeHardwareSourceId(string $sourceId): bool
    {
        return self::isRadiumBoxHardwareSourceId($sourceId)
            || self::looksLikeRdServiceInHardwareSourceId($sourceId)
            || self::looksLikeRdServiceNetHardwareSourceId($sourceId);
    }

    public static function isRdServiceNetHardwareRequest(ChannelOrderIngestRequest $request): bool
    {
        if ($request->channel !== StatutoryInvoiceChannel::RdServiceNet) {
            return false;
        }

        if (! self::looksLikeRdServiceNetHardwareSourceId($request->sourceId)) {
            return false;
        }

        $type = strtolower(trim((string) ($request->metadata['source_order_type'] ?? '')));

        return $type === 'hardware_direct_buy';
    }

    public static function looksLikeRdServiceNetHardwareSourceId(string $sourceId): bool
    {
        $parsed = BusinessOrderId::parse($sourceId);
        if ($parsed !== null) {
            return $parsed['hardware'] === true
                && $parsed['owner'] === 'rdservice.net'
                && $parsed['prefix'] === self::RNP_SOURCE_PREFIX;
        }

        $normalized = strtoupper(trim($sourceId));

        return (bool) preg_match('/^RNP\d+$/i', $normalized);
    }

    public static function isRadiumBoxHardwareSourceId(string $sourceId): bool
    {
        $parsed = BusinessOrderId::parse($sourceId);
        if ($parsed !== null && $parsed['owner'] === 'radiumbox.com') {
            return self::isRadiumBoxDeskFulfilmentProductPrefix($parsed['prefix'])
                && $parsed['hardware'] === true;
        }

        $normalized = strtoupper(trim($sourceId));

        foreach (self::HARDWARE_SOURCE_PREFIXES as $prefix) {
            if ($prefix !== '' && str_starts_with($normalized, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * RadiumBox commerce_order source ids that may use the Desk hardware fulfilment lane.
     * RB* service orders and non-product prefixes remain excluded.
     */
    public static function isRadiumBoxDeskFulfilmentProductPrefix(string $prefix): bool
    {
        return in_array(strtoupper(trim($prefix)), ['RDE', 'RBP'], true);
    }

    public static function isFrozenSourceId(string $sourceId): bool
    {
        return in_array(strtoupper(trim($sourceId)), self::FROZEN_SOURCE_IDS, true);
    }

    /**
     * Frozen for fulfilment unless a Desk-local recovered-Commerce authorization matches.
     * Channel ingest still uses isFrozenSourceId() so Box handoff replay cannot open HF.
     */
    public static function isFrozenForFulfilment(string $sourceId, ?CommerceOrder $order = null): bool
    {
        if (! self::isFrozenSourceId($sourceId)) {
            return false;
        }

        $resolved = $order;
        if ($resolved === null) {
            $matches = CommerceOrder::query()
                ->whereRaw('UPPER(source_id) = ?', [strtoupper(trim($sourceId))])
                ->get();
            if ($matches->count() !== 1) {
                return true;
            }
            $resolved = $matches->first();
        }

        if (strcasecmp((string) $resolved->source_id, trim($sourceId)) !== 0) {
            return true;
        }

        return ! app(HardwareRecoveredFulfilmentAuthorization::class)->isAuthorized($resolved);
    }

    public static function isHoldSourceId(string $sourceId): bool
    {
        $normalized = strtoupper(trim($sourceId));
        if (in_array($normalized, self::HOLD_SOURCE_IDS, true)) {
            return true;
        }

        $configured = config('hardware_fulfilment.hold_source_ids', []);
        if (! is_array($configured)) {
            return false;
        }

        $extra = array_map(
            static fn (mixed $value): string => strtoupper(trim((string) $value)),
            $configured,
        );

        return in_array($normalized, $extra, true);
    }

    public static function isBlockedUntilAuthorized(string $sourceId): bool
    {
        return in_array(strtoupper(trim($sourceId)), self::BLOCKED_UNTIL_AUTHORIZED_SOURCE_IDS, true);
    }

    public static function cutoffInstant(): Carbon
    {
        return Carbon::parse(self::CUTOFF_IST, self::CUTOFF_TIMEZONE);
    }

    /**
     * Format an instant for comparison against Desk `orders.created_at`.
     * That column is a naive DATETIME persisted in the application timezone
     * (Asia/Kolkata). Do not bind a UTC-converted clock against it.
     */
    public static function createdAtSqlBound(Carbon $instant): string
    {
        return $instant->copy()->timezone(self::CUTOFF_TIMEZONE)->format('Y-m-d H:i:s');
    }

    public static function isOnOrAfterCutoff(?Carbon $orderedAt): bool
    {
        if ($orderedAt === null) {
            return false;
        }

        return $orderedAt->copy()->timezone(self::CUTOFF_TIMEZONE)->gte(self::cutoffInstant());
    }

    /**
     * Legacy backfill ingested rows before {@see self::CUTOFF_IST} must not clutter the Hardware Dashboard.
     * Read-only filter; rows remain in the database for Customer 360 and Search.
     *
     * @param  Builder<HardwareFulfilment>  $query
     */
    public static function excludePreCutoffIngested(Builder $query): void
    {
        $cutoff = self::createdAtSqlBound(self::cutoffInstant());

        $query->whereNot(function (Builder $legacyIngested) use ($cutoff): void {
            $legacyIngested
                ->where('hardware_fulfilments.state', HardwareFulfilmentState::Ingested->value)
                ->where(function (Builder $early) use ($cutoff): void {
                    $early->whereExists(function ($commerce) use ($cutoff): void {
                        $commerce->selectRaw('1')
                            ->from('commerce_orders')
                            ->whereColumn('commerce_orders.id', 'hardware_fulfilments.commerce_order_id')
                            ->where('commerce_orders.ordered_at', '<', $cutoff);
                    })->orWhere(function (Builder $fallback) use ($cutoff): void {
                        $fallback->whereNotExists(function ($commerce): void {
                            $commerce->selectRaw('1')
                                ->from('commerce_orders')
                                ->whereColumn('commerce_orders.id', 'hardware_fulfilments.commerce_order_id')
                                ->whereNotNull('commerce_orders.ordered_at');
                        })->where('hardware_fulfilments.ingested_at', '<', $cutoff);
                    });
                });
        });
    }

    public static function isPreCutoffIngestedHiddenFromHardwareDashboard(HardwareFulfilment $fulfilment): bool
    {
        $state = $fulfilment->state instanceof HardwareFulfilmentState
            ? $fulfilment->state
            : HardwareFulfilmentState::tryFrom((string) $fulfilment->state);
        if ($state !== HardwareFulfilmentState::Ingested) {
            return false;
        }

        $orderedAt = $fulfilment->commerceOrder?->ordered_at;
        if ($orderedAt !== null) {
            $orderedCarbon = $orderedAt instanceof Carbon
                ? $orderedAt
                : Carbon::parse((string) $orderedAt, self::CUTOFF_TIMEZONE);

            return ! self::isOnOrAfterCutoff($orderedCarbon);
        }

        $ingestedAt = $fulfilment->ingested_at;
        if ($ingestedAt === null) {
            return true;
        }

        return $ingestedAt->copy()->timezone(self::CUTOFF_TIMEZONE)->lt(self::cutoffInstant());
    }

    public static function assertSingularIdentifier(string $raw): string
    {
        $id = trim($raw);
        if ($id === '') {
            throw ValidationException::withMessages([
                'id' => 'desk:fulfil-hardware requires exactly one explicit order or fulfilment id.',
            ]);
        }

        $lower = strtolower($id);
        if (in_array($lower, ['all', 'batch', '*', 'any'], true)) {
            throw ValidationException::withMessages([
                'id' => 'Batch or implicit fulfilment is refused. Supply exactly one source id.',
            ]);
        }

        if (str_contains($id, ',') || preg_match('/\s/', $id) === 1) {
            throw ValidationException::withMessages([
                'id' => 'Multiple identifiers are refused. Supply exactly one source id.',
            ]);
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function metadataShowsHold(?array $metadata): bool
    {
        if ($metadata === null) {
            return false;
        }

        foreach (['owner_hold', 'hold', 'fulfilment_hold'] as $key) {
            if (array_key_exists($key, $metadata) && filter_var($metadata[$key], FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        $flag = strtoupper(trim((string) ($metadata['fulfilment_status'] ?? '')));

        return $flag === 'HOLD';
    }

    /**
     * Box channel ingest persists business metadata; cancelled orders must not open fulfilment.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public static function metadataShowsCancelled(?array $metadata): bool
    {
        if ($metadata === null) {
            return false;
        }

        foreach (['order_status', 'radiumbox_order_status', 'ordertype', 'order_type'] as $key) {
            if (! array_key_exists($key, $metadata)) {
                continue;
            }
            $normalized = strtolower(trim((string) $metadata[$key]));
            if ($normalized === '') {
                continue;
            }
            if (in_array($normalized, ['cancelled', 'canceled', 'void', 'voided', 'expired'], true)
                || str_contains($normalized, 'cancel')
                || str_contains($normalized, 'void')
                || str_contains($normalized, 'expired')) {
                return true;
            }
        }

        $flag = strtoupper(trim((string) ($metadata['fulfilment_status'] ?? '')));

        return in_array($flag, ['CANCELLED', 'CANCELED', 'VOID', 'VOIDED'], true);
    }

    public static function commerceOrderVoidsFulfilment(CommerceOrder $order): bool
    {
        if (! self::isPaidCommerceOrder($order)) {
            return true;
        }

        if (in_array($order->status, [CommerceOrderStatus::Rejected, CommerceOrderStatus::Failed], true)) {
            return true;
        }

        if (HardwareFulfilmentCancellationGuard::isBlocked($order)) {
            return true;
        }

        return self::metadataShowsCancelled($order->metadata);
    }

    public static function isPaidCommerceOrder(CommerceOrder $order): bool
    {
        return strtolower(trim((string) $order->payment_status)) === 'paid';
    }

    public static function hasHardwareLines(CommerceOrder $order): bool
    {
        foreach ($order->items as $item) {
            if (self::isPhysicalCommerceItem($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Commerce hardware orders cannot take the Finance Hub service mint path.
     * A fulfilment row, or a hardware source id with physical lines, requires
     * completed serial allocation before the statutory invoice.
     */
    public static function requiresSerialAllocatedInvoice(CommerceOrder $order): bool
    {
        $order->loadMissing(['items', 'hardwareFulfilment']);

        if ($order->hardwareFulfilment !== null) {
            return true;
        }

        return self::looksLikeHardwareSourceId((string) $order->source_id)
            && self::hasHardwareLines($order);
    }

    /**
     * Isolated recovered-Commerce and isolated-step gates for a Commerce order.
     * Frozen sources stay blocked unless a matching recovered-Commerce authorization exists.
     * Call this before opening a hardware fulfilment so a later isolated-target
     * check cannot create a row and then report failure.
     */
    public static function assertIsolatedCommerceOrder(CommerceOrder $order): void
    {
        $sourceId = (string) $order->source_id;

        if (self::isFrozenForFulfilment($sourceId, $order)) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Frozen pending hardware orders cannot use the isolated fulfilment path.',
            ]);
        }

        if (self::isHoldSourceId($sourceId) || self::metadataShowsHold($order->metadata)) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Owner-HOLD hardware orders cannot use the isolated fulfilment path.',
            ]);
        }

        if (self::isBlockedUntilAuthorized($sourceId)) {
            throw ValidationException::withMessages([
                'fulfilment' => 'This source id is not authorized for isolated fulfilment yet.',
            ]);
        }

        if (! self::isPaidCommerceOrder($order)) {
            throw ValidationException::withMessages([
                'payment' => 'Isolated fulfilment requires a paid commerce order.',
            ]);
        }

        if (self::commerceOrderVoidsFulfilment($order)) {
            throw ValidationException::withMessages([
                'payment' => 'Cancelled or voided commerce orders cannot open hardware fulfilment.',
            ]);
        }

        if (! self::hasHardwareLines($order)) {
            throw ValidationException::withMessages([
                'hardware' => 'Isolated fulfilment requires a physical hardware line.',
            ]);
        }

        if ($order->ordered_at === null) {
            throw ValidationException::withMessages([
                'orderdate' => 'Isolated fulfilment requires a persisted business order date. created_at is not substituted.',
            ]);
        }

        if (! self::isOnOrAfterCutoff($order->ordered_at)) {
            throw ValidationException::withMessages([
                'orderdate' => 'Isolated fulfilment accepts business orderdate on or after 2026-09-05 00:00:00 IST only.',
            ]);
        }
    }

    public static function assertIsolatedTarget(HardwareFulfilment $fulfilment, CommerceOrder $order): void
    {
        if ((int) $fulfilment->commerce_order_id !== (int) $order->id
            || strcasecmp((string) $fulfilment->source_id, (string) $order->source_id) !== 0) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Hardware fulfilment does not belong to the selected commerce order.',
            ]);
        }

        self::assertIsolatedCommerceOrder($order);

        if (self::metadataShowsHold($fulfilment->metadata)) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Owner-HOLD hardware orders cannot use the isolated fulfilment path.',
            ]);
        }
    }

    /**
     * Non-throwing view of assertIsolatedTarget() for operator classification.
     * Does not change fulfilment state.
     */
    public static function isolatedTargetBlocker(HardwareFulfilment $fulfilment, ?CommerceOrder $order): ?string
    {
        if ($order === null) {
            return 'Hardware fulfilment is missing its commerce order.';
        }

        $order->loadMissing('items');

        try {
            self::assertIsolatedTarget($fulfilment, $order);

            return null;
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        }
    }
}
