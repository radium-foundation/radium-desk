<?php

namespace App\Services\Shipping;

use App\Enums\ShiprocketTrackNormalized;
use App\Services\Shipping\Data\ShiprocketTrackResult;

/**
 * Maps verified Shiprocket track payloads to Desk-normalized movement.
 */
final class ShiprocketTrackingNormalizer
{
    /** @var list<int> Production-verified Shiprocket status ids for Out for Pickup. */
    private const OUT_FOR_PICKUP_STATUS_IDS = [19];

    /** @var list<int> Production-verified Shiprocket status ids for pickup queued / generated. */
    private const PICKUP_QUEUED_STATUS_IDS = [3];

    /**
     * @return array{provider_track_status: string, normalized: ShiprocketTrackNormalized}
     */
    public static function normalize(ShiprocketTrackResult $result): array
    {
        $activity = self::firstActivity($result);
        $activityStatus = trim((string) ($activity['current_status'] ?? $activity['activity'] ?? ''));
        $activityStatusId = isset($activity['current_status_id']) && is_numeric($activity['current_status_id'])
            ? (int) $activity['current_status_id']
            : null;
        $rawStatus = trim($result->status);

        $label = $activityStatus;
        if ($label === '' && $rawStatus !== '' && ! is_numeric($rawStatus)) {
            $label = $rawStatus;
        }
        if ($label === '' && $rawStatus !== '') {
            $label = $rawStatus;
        }

        return [
            'provider_track_status' => $label !== '' ? $label : 'unknown',
            'normalized' => self::normalizeLabel($label, $rawStatus, $activityStatusId),
        ];
    }

    public static function pickupAlreadyAdvanced(ShiprocketTrackResult $result): bool
    {
        return in_array(self::normalize($result)['normalized'], self::advancedPickupStates(), true);
    }

    /**
     * @return list<ShiprocketTrackNormalized>
     */
    public static function advancedPickupStates(): array
    {
        return [
            ShiprocketTrackNormalized::PickupQueued,
            ShiprocketTrackNormalized::OutForPickup,
            ShiprocketTrackNormalized::PickedUp,
            ShiprocketTrackNormalized::InTransit,
            ShiprocketTrackNormalized::Delivered,
        ];
    }

    /**
     * Latest courier milestone across the stored enum and any newer scan text.
     * A stale normalized value must not hide a later provider scan.
     */
    public static function freshest(?string $normalized, ?string ...$texts): ?ShiprocketTrackNormalized
    {
        $best = ShiprocketTrackNormalized::tryFrom(trim((string) $normalized));

        foreach ($texts as $text) {
            $parsed = self::parseLoose($text);
            if ($parsed === null) {
                continue;
            }

            if ($best === null || $parsed->movementRank() > $best->movementRank()) {
                $best = $parsed;
            }
        }

        return $best;
    }

    public static function pickupAdvancedOnShipment(?string $normalizedValue, ?\DateTimeInterface $pickupRequestedAt): bool
    {
        if ($pickupRequestedAt !== null) {
            return true;
        }

        $normalized = ShiprocketTrackNormalized::tryFrom(trim((string) $normalizedValue));

        return $normalized !== null && in_array($normalized, self::advancedPickupStates(), true);
    }

    /** Production-verified Shiprocket status id for provider-side pickup failure (e.g. instant pickup). */
    private const PICKUP_ERROR_STATUS_IDS = [13];

    public static function pickupErrorOnTrack(ShiprocketTrackResult $result): bool
    {
        $activity = self::firstActivity($result);
        $activityStatusId = isset($activity['current_status_id']) && is_numeric($activity['current_status_id'])
            ? (int) $activity['current_status_id']
            : null;

        if ($activityStatusId !== null && in_array($activityStatusId, self::PICKUP_ERROR_STATUS_IDS, true)) {
            return true;
        }

        $rawStatus = trim($result->status);
        if ($rawStatus !== '' && ctype_digit($rawStatus) && in_array((int) $rawStatus, self::PICKUP_ERROR_STATUS_IDS, true)) {
            return true;
        }

        $label = trim((string) ($activity['current_status'] ?? ''));
        if ($label === '' && ! is_numeric($rawStatus)) {
            $label = $rawStatus;
        }

        return self::isPickupErrorLabel($label);
    }

    public static function isPickupErrorLabel(?string $providerTrackStatus): bool
    {
        $haystack = strtolower(trim((string) $providerTrackStatus));

        return $haystack !== '' && str_contains($haystack, 'pickup error');
    }

    private static function parseLoose(?string $text): ?ShiprocketTrackNormalized
    {
        $raw = trim((string) $text);
        if ($raw === '') {
            return null;
        }

        $direct = ShiprocketTrackNormalized::tryFrom($raw);
        if ($direct !== null && $direct !== ShiprocketTrackNormalized::Unknown) {
            return $direct;
        }

        $parsed = self::normalizeLabel($raw, $raw, null);

        return $parsed === ShiprocketTrackNormalized::Unknown ? null : $parsed;
    }

    private static function normalizeLabel(string $label, string $rawStatus, ?int $activityStatusId): ShiprocketTrackNormalized
    {
        if ($activityStatusId !== null && in_array($activityStatusId, self::OUT_FOR_PICKUP_STATUS_IDS, true)) {
            return ShiprocketTrackNormalized::OutForPickup;
        }

        if ($activityStatusId !== null && in_array($activityStatusId, self::PICKUP_QUEUED_STATUS_IDS, true)) {
            return ShiprocketTrackNormalized::PickupQueued;
        }

        if ($rawStatus !== '' && ctype_digit($rawStatus) && in_array((int) $rawStatus, self::OUT_FOR_PICKUP_STATUS_IDS, true)) {
            return ShiprocketTrackNormalized::OutForPickup;
        }

        if ($rawStatus !== '' && ctype_digit($rawStatus) && in_array((int) $rawStatus, self::PICKUP_QUEUED_STATUS_IDS, true)) {
            return ShiprocketTrackNormalized::PickupQueued;
        }

        $haystack = strtolower(trim($label.' '.$rawStatus));

        return match (true) {
            str_contains($haystack, 'rto') => ShiprocketTrackNormalized::Rto,
            self::indicatesNdr($haystack) => ShiprocketTrackNormalized::Ndr,
            str_contains($haystack, 'out for delivery'), str_contains($haystack, 'out_for_delivery') => ShiprocketTrackNormalized::OutForDelivery,
            str_contains($haystack, 'delivered') => ShiprocketTrackNormalized::Delivered,
            str_contains($haystack, 'in transit'), str_contains($haystack, 'in_transit') => ShiprocketTrackNormalized::InTransit,
            str_contains($haystack, 'picked up'), str_contains($haystack, 'picked_up') => ShiprocketTrackNormalized::PickedUp,
            str_contains($haystack, 'out for pickup'), str_contains($haystack, 'out_for_pickup') => ShiprocketTrackNormalized::OutForPickup,
            str_contains($haystack, 'pickup generated'), str_contains($haystack, 'pickup queued'), str_contains($haystack, 'pickup_requested'), str_contains($haystack, 'pickup scheduled') => ShiprocketTrackNormalized::PickupQueued,
            default => ShiprocketTrackNormalized::Unknown,
        };
    }

    private static function indicatesNdr(string $haystack): bool
    {
        if (str_contains($haystack, 'ndr')
            || str_contains($haystack, 'non delivery')
            || str_contains($haystack, 'non-delivery')
            || str_contains($haystack, 'failed delivery')
            || str_contains($haystack, 'delivery failed')
            || str_contains($haystack, 'delivery attempt failed')) {
            return true;
        }

        if (preg_match('/\bexception\b/', $haystack) !== 1) {
            return false;
        }

        return ! (str_contains($haystack, 'pickup') && ! str_contains($haystack, 'delivery'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function firstActivity(ShiprocketTrackResult $result): array
    {
        $first = $result->activities[0] ?? null;

        return is_array($first) ? $first : [];
    }
}
