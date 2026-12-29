<?php

namespace App\Services\Shipping;

use App\Services\Shipping\Data\ParsedShipmentTrackFields;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Str;

/**
 * Extracts Desk-safe tracking fields from Shiprocket track JSON (tracking_data shape).
 */
final class ShiprocketTrackPayloadParser
{
    /**
     * @param  array<string, mixed>  $tracking
     * @return array{
     *     last_scan_activity: ?string,
     *     last_scan_location: ?string,
     *     last_scan_at: ?Carbon,
     *     provider_edd_at: ?Carbon,
     *     provider_delivered_at: ?Carbon,
     *     tracking_url: ?string,
     * }
     */
    public static function parse(array $tracking): ParsedShipmentTrackFields
    {
        $scan = self::latestMeaningfulScan($tracking);
        $edd = self::parseTimestamp(
            $tracking['edd'] ?? $tracking['expected_delivery_date'] ?? $tracking['etd'] ?? null,
        );

        $deliveredAt = null;
        if (self::activityIndicatesCustomerDelivered($scan)) {
            $deliveredAt = $scan['at'] ?? null;
        }
        if ($deliveredAt === null && ! self::scanDeniesCustomerDelivery($scan)) {
            $deliveredAt = self::parseTimestamp($tracking['delivered_date'] ?? $tracking['delivered_on'] ?? null)
                ?? self::rowDeliveredAt($tracking);
        }

        return new ParsedShipmentTrackFields(
            lastScanActivity: $scan['activity'] ?? null,
            lastScanLocation: $scan['location'] ?? null,
            lastScanAt: $scan['at'] ?? null,
            providerEddAt: $edd,
            providerDeliveredAt: $deliveredAt,
            trackingUrl: self::httpsTrackingUrl($tracking['track_url'] ?? $tracking['tracking_url'] ?? null),
        );
    }

    /**
     * Shiprocket's track API reports `delivered_date` on each `shipment_track` row.
     *
     * @param  array<string, mixed>  $tracking
     */
    private static function rowDeliveredAt(array $tracking): ?Carbon
    {
        $rows = $tracking['shipment_track'] ?? null;
        if (! is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $status = strtolower(trim((string) ($row['current_status'] ?? $row['activity'] ?? '')));
            if (ShiprocketTrackingNormalizer::indicatesRto($status)
                || ShiprocketTrackingNormalizer::indicatesNonDelivery($status)) {
                continue;
            }

            foreach (['delivered_date', 'delivered_on'] as $key) {
                $value = $row[$key] ?? null;
                if (! is_string($value) && ! is_int($value)) {
                    continue;
                }

                $parsed = self::parseTimestamp($value);
                // Reject placeholders such as "0000-00-00 00:00:00" or 0.
                if ($parsed !== null && $parsed->year >= 2000) {
                    return $parsed;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $tracking
     * @return array{activity: ?string, location: ?string, at: ?Carbon}
     */
    private static function latestMeaningfulScan(array $tracking): array
    {
        $rows = $tracking['shipment_track'] ?? null;
        if (! is_array($rows) || $rows === []) {
            return ['activity' => null, 'location' => null, 'at' => null];
        }

        $best = null;
        $bestTime = null;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $activity = trim((string) ($row['current_status'] ?? $row['activity'] ?? ''));
            if ($activity === '') {
                continue;
            }

            $at = self::parseActivityTimestamp($row);
            if ($at === null) {
                if ($best === null) {
                    $best = [
                        'activity' => self::sanitizeText($activity),
                        'location' => self::scanLocation($row),
                        'at' => null,
                    ];
                }

                continue;
            }

            if ($bestTime === null || $at->greaterThan($bestTime)) {
                $bestTime = $at;
                $best = [
                    'activity' => self::sanitizeText($activity),
                    'location' => self::scanLocation($row),
                    'at' => $at,
                ];
            }
        }

        if ($best !== null) {
            return $best;
        }

        $first = is_array($rows[0] ?? null) ? $rows[0] : [];
        $activity = trim((string) ($first['current_status'] ?? $first['activity'] ?? ''));

        return [
            'activity' => $activity !== '' ? self::sanitizeText($activity) : null,
            'location' => self::scanLocation($first),
            'at' => self::parseActivityTimestamp($first),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function scanLocation(array $row): ?string
    {
        foreach (['location', 'sr-status-location', 'status_location', 'city', 'current_location'] as $key) {
            $value = trim((string) ($row[$key] ?? ''));
            if ($value !== '') {
                return self::sanitizeText(Str::limit($value, 191, ''));
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function parseActivityTimestamp(array $row): ?Carbon
    {
        foreach (['date', 'updated_time', 'status_date', 'scan_date', 'activity_date'] as $key) {
            $parsed = self::parseTimestamp($row[$key] ?? null);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    private static function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy();
        }

        if (is_numeric($value)) {
            try {
                return Carbon::createFromTimestamp((int) $value);
            } catch (InvalidFormatException) {
                return null;
            }
        }

        $string = trim((string) $value);
        if ($string === '') {
            return null;
        }

        try {
            return Carbon::parse($string);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private static function httpsTrackingUrl(mixed $url): ?string
    {
        $string = trim((string) $url);
        if ($string === '') {
            return null;
        }

        if (! str_starts_with(strtolower($string), 'https://')) {
            return null;
        }

        $host = parse_url($string, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return Str::limit($string, 1024, '');
    }

    /**
     * @param  array{activity: ?string, location: ?string, at: ?Carbon}|null  $scan
     */
    private static function activityIndicatesCustomerDelivered(?array $scan): bool
    {
        if ($scan === null || ($scan['activity'] ?? null) === null) {
            return false;
        }

        return ShiprocketTrackingNormalizer::isCustomerDeliveryText((string) $scan['activity']);
    }

    /**
     * @param  array{activity: ?string, location: ?string, at: ?Carbon}|null  $scan
     */
    private static function scanDeniesCustomerDelivery(?array $scan): bool
    {
        if ($scan === null || ($scan['activity'] ?? null) === null) {
            return false;
        }

        $haystack = strtolower((string) $scan['activity']);

        return ShiprocketTrackingNormalizer::indicatesRto($haystack)
            || ShiprocketTrackingNormalizer::indicatesNonDelivery($haystack);
    }

    private static function sanitizeText(string $value): string
    {
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);

        return Str::limit($value, 500, '');
    }
}
