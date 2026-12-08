<?php

namespace App\Support\HardwareFulfilment;

use App\Enums\ShiprocketTrackNormalized;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Hardware workspace STATUS pill.
 *
 * Normal in-transit movement stays "In Transit". Actionable exceptions use a
 * fixed precedence and never copy city-by-city courier scan text into the pill.
 */
final class HardwareWorkspaceTransitStatus
{
    /**
     * @var list<string>
     */
    private const COURIER_LABELS = [
        'Pickup queued',
        'Out for Pickup',
        'Ready for Pickup',
        'Picked Up',
        'In Transit',
        'Out for Delivery',
        'Delivered',
        'NDR',
        'NDR / Exception',
        'NDR / Failed',
        'RTO',
        'Delayed',
    ];

    public static function resolve(
        string $currentLabel,
        ?string $normalized = null,
        ?string $providerStatus = null,
        ?string $lastScanActivity = null,
        DateTimeInterface|string|null $edd = null,
        ?DateTimeInterface $now = null,
    ): string {
        if (! in_array($currentLabel, self::COURIER_LABELS, true)) {
            return $currentLabel;
        }

        $signals = self::signals($normalized, $providerStatus, $lastScanActivity);
        $latestScan = ShiprocketTrackingNormalizer::freshest(null, $lastScanActivity);

        // "RTO Delivered" and "Undelivered-*" are not customer delivery. A latest
        // scan that says RTO or NDR stays that way even when a stale normalized
        // value says delivered ("undelivered" contains the substring "delivered").
        if ($latestScan === ShiprocketTrackNormalized::Rto) {
            return 'RTO';
        }

        if ($latestScan === ShiprocketTrackNormalized::Ndr) {
            return 'NDR / Failed';
        }

        if (self::has($signals, ShiprocketTrackNormalized::Delivered)) {
            return 'Delivered';
        }

        if (self::has($signals, ShiprocketTrackNormalized::Rto)) {
            return 'RTO';
        }

        if (self::has($signals, ShiprocketTrackNormalized::Ndr)) {
            return 'NDR / Failed';
        }

        if (self::has($signals, ShiprocketTrackNormalized::OutForDelivery)) {
            return 'Out for Delivery';
        }

        if (self::has($signals, ShiprocketTrackNormalized::InTransit)
            || ($signals === [] && $currentLabel === 'In Transit')) {
            return self::eddIsStrictlyBeforeToday($edd, $now) ? 'Delayed' : 'In Transit';
        }

        if (self::has($signals, ShiprocketTrackNormalized::PickedUp) || ($signals === [] && $currentLabel === 'Picked Up')) {
            return 'Picked Up';
        }

        if ($signals === [] && $currentLabel === 'Ready for Pickup') {
            return 'Ready for Pickup';
        }

        if (self::has($signals, ShiprocketTrackNormalized::OutForPickup) || ($signals === [] && $currentLabel === 'Out for Pickup')) {
            return 'Out for Pickup';
        }

        if (self::has($signals, ShiprocketTrackNormalized::PickupQueued) || ($signals === [] && $currentLabel === 'Pickup queued')) {
            return 'Pickup queued';
        }

        if ($signals === [] && in_array($currentLabel, ['NDR', 'NDR / Exception', 'NDR / Failed'], true)) {
            return 'NDR / Failed';
        }

        if ($signals === [] && $currentLabel === 'RTO') {
            return 'RTO';
        }

        return $currentLabel;
    }

    public static function tone(string $label): ?string
    {
        return match ($label) {
            'Delivered' => 'delivered',
            'RTO' => 'rto',
            'NDR / Failed', 'NDR / Exception', 'NDR' => 'ndr',
            'Out for Delivery' => 'delivery',
            'Delayed' => 'delayed',
            'In Transit' => 'transit',
            'Picked Up' => 'picked',
            'Ready for Pickup' => 'pickup',
            default => null,
        };
    }

    public static function eddIsStrictlyBeforeToday(DateTimeInterface|string|null $edd, ?DateTimeInterface $now = null): bool
    {
        if ($edd === null || $edd === '') {
            return false;
        }

        $timezone = 'Asia/Kolkata';
        $today = Carbon::parse($now ?? Carbon::now($timezone))->timezone($timezone)->startOfDay();

        try {
            $eddDay = $edd instanceof DateTimeInterface
                ? Carbon::parse($edd)->timezone($timezone)->startOfDay()
                : Carbon::parse($edd, $timezone)->timezone($timezone)->startOfDay();
        } catch (\Throwable) {
            return false;
        }

        return $eddDay->lt($today);
    }

    /**
     * @return list<ShiprocketTrackNormalized>
     */
    private static function signals(?string $normalized, ?string $providerStatus, ?string $lastScanActivity): array
    {
        $signals = [];
        $direct = ShiprocketTrackNormalized::tryFrom(trim((string) $normalized));
        if ($direct !== null && $direct !== ShiprocketTrackNormalized::Unknown) {
            $signals[] = $direct;
        }

        foreach ([$providerStatus, $lastScanActivity] as $text) {
            $parsed = ShiprocketTrackingNormalizer::freshest(null, $text);
            if ($parsed !== null && $parsed !== ShiprocketTrackNormalized::Unknown) {
                $signals[] = $parsed;
            }
        }

        return $signals;
    }

    /**
     * @param  list<ShiprocketTrackNormalized>  $signals
     */
    private static function has(array $signals, ShiprocketTrackNormalized $needle): bool
    {
        return in_array($needle, $signals, true);
    }
}
