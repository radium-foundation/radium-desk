<?php

namespace App\Services\HardwareFulfilment;

/**
 * Classifies Hardware workspace `q` so order ids, serials, and phones can use
 * indexed prefix lookups instead of leading-wildcard scans.
 */
final class HardwareWorkspaceSearchLookup
{
    /** @var list<string> */
    public const ORDER_ID_PREFIXES = ['RDE', 'RBP', 'RNP', 'RIN', 'RDP', 'HW'];

    /**
     * @return array{kind: 'none'|'order_id'|'serial'|'phone'|'text', token: string, prefix: string}
     */
    public static function classify(string $search): array
    {
        $token = trim($search);
        if ($token === '') {
            return ['kind' => 'none', 'token' => '', 'prefix' => ''];
        }

        $digits = preg_replace('/\D+/', '', $token) ?? '';
        if (preg_match('/^\+?[\d\s().-]{6,20}$/', $token) === 1 && strlen($digits) >= 6 && strlen($digits) <= 15) {
            return ['kind' => 'phone', 'token' => $digits, 'prefix' => $digits.'%'];
        }

        $prefixes = implode('|', self::ORDER_ID_PREFIXES);
        if (preg_match('/^(?:'.$prefixes.')[A-Z0-9-]*$/i', $token) === 1) {
            $normalized = strtoupper($token);

            return ['kind' => 'order_id', 'token' => $normalized, 'prefix' => $normalized.'%'];
        }

        if (! str_contains($token, ' ') && preg_match('/\d/', $token) === 1 && preg_match('/^[A-Za-z0-9-]{4,80}$/', $token) === 1) {
            return ['kind' => 'serial', 'token' => $token, 'prefix' => $token.'%'];
        }

        return ['kind' => 'text', 'token' => $token, 'prefix' => '%'.$token.'%'];
    }

    /**
     * @param  array{kind: string, token: string, prefix: string}  $lookup
     */
    public static function includesHardwareSourceOrders(array $lookup): bool
    {
        if (in_array($lookup['kind'], ['none', 'text', 'phone'], true)) {
            return true;
        }

        if ($lookup['kind'] !== 'order_id') {
            return false;
        }

        foreach (HardwareFulfilmentEligibility::HARDWARE_SOURCE_PREFIXES as $prefix) {
            if (self::prefixesOverlap($lookup['token'], $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{kind: string, token: string, prefix: string}  $lookup
     */
    public static function includesRinOrders(array $lookup): bool
    {
        if (in_array($lookup['kind'], ['none', 'text', 'phone'], true)) {
            return true;
        }

        if ($lookup['kind'] !== 'order_id') {
            return false;
        }

        return self::prefixesOverlap($lookup['token'], 'RIN');
    }

    public static function prefixesOverlap(string $token, string $requiredPrefix): bool
    {
        $token = strtoupper($token);
        $requiredPrefix = strtoupper($requiredPrefix);

        return str_starts_with($token, $requiredPrefix) || str_starts_with($requiredPrefix, $token);
    }
}
