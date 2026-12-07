<?php

namespace App\Support\Finance;

/**
 * Official Indian states and union territories for place-of-supply selection.
 *
 * This is a UI/validation list only. It is not a GST split table and does not
 * derive seller GSTIN, series, or CGST/SGST/IGST.
 */
final class IndianStates
{
    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return [
            'Andaman and Nicobar Islands',
            'Andhra Pradesh',
            'Arunachal Pradesh',
            'Assam',
            'Bihar',
            'Chandigarh',
            'Chhattisgarh',
            'Dadra and Nagar Haveli and Daman and Diu',
            'Delhi',
            'Goa',
            'Gujarat',
            'Haryana',
            'Himachal Pradesh',
            'Jammu and Kashmir',
            'Jharkhand',
            'Karnataka',
            'Kerala',
            'Ladakh',
            'Lakshadweep',
            'Madhya Pradesh',
            'Maharashtra',
            'Manipur',
            'Meghalaya',
            'Mizoram',
            'Nagaland',
            'Odisha',
            'Puducherry',
            'Punjab',
            'Rajasthan',
            'Sikkim',
            'Tamil Nadu',
            'Telangana',
            'Tripura',
            'Uttar Pradesh',
            'Uttarakhand',
            'West Bengal',
        ];
    }

    public static function contains(?string $name): bool
    {
        if ($name === null) {
            return false;
        }

        $name = trim($name);

        return $name !== '' && in_array($name, self::names(), true);
    }

    /**
     * Official state/UT name for an exact registry name or known legacy alias.
     *
     * Matching is case-insensitive. Extra whitespace is collapsed, and "&"
     * and "and" are interchangeable. Free-text address lines are not parsed.
     * Blank and unrecognised values return null so callers fail closed.
     */
    public static function canonical(?string $name): ?string
    {
        $key = self::matchKey($name);
        if ($key === null) {
            return null;
        }

        return self::matchIndex()[$key] ?? null;
    }

    /**
     * Rewrite a structured address state when it is an exact known name.
     * Unknown state values are left unchanged and are not inferred from other fields.
     *
     * @param  array<string, mixed>|null  $structured
     * @return array<string, mixed>|null
     */
    public static function withCanonicalState(?array $structured): ?array
    {
        if ($structured === null || ! array_key_exists('state', $structured)) {
            return $structured;
        }

        $state = $structured['state'];
        if (! is_string($state) && ! is_numeric($state)) {
            return $structured;
        }

        $canonical = self::canonical((string) $state);
        if ($canonical === null) {
            return $structured;
        }

        $structured['state'] = $canonical;

        return $structured;
    }

    /**
     * @return array<string, string> match key => official IndianStates name
     */
    private static function matchIndex(): array
    {
        static $index = null;
        if ($index !== null) {
            return $index;
        }

        $index = [];
        foreach (self::names() as $name) {
            $key = self::matchKey($name);
            if ($key !== null) {
                $index[$key] = $name;
            }
        }

        foreach (self::legacyAliases() as $alias => $canonical) {
            $key = self::matchKey($alias);
            if ($key !== null && ! isset($index[$key]) && self::contains($canonical)) {
                $index[$key] = $canonical;
            }
        }

        return $index;
    }

    /**
     * Former official names. Keys are normalized by matchKey().
     *
     * @return array<string, string>
     */
    private static function legacyAliases(): array
    {
        $mergedUt = 'Dadra and Nagar Haveli and Daman and Diu';

        return [
            'Daman and Diu' => $mergedUt,
            'Dadra and Nagar Haveli' => $mergedUt,
            'Orissa' => 'Odisha',
            'Pondicherry' => 'Puducherry',
            'Uttaranchal' => 'Uttarakhand',
            'NCT of Delhi' => 'Delhi',
            'Delhi NCR' => 'Delhi',
            'New Delhi' => 'Delhi',
            'Andaman and Nicobar' => 'Andaman and Nicobar Islands',
        ];
    }

    private static function matchKey(?string $name): ?string
    {
        if (! is_string($name) && ! is_numeric($name)) {
            return null;
        }

        $name = str_replace(['&', "\u{00A0}"], [' and ', ' '], trim((string) $name));
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $name = strtolower(trim($name));

        return $name === '' ? null : $name;
    }
}
