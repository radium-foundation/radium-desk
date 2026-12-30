<?php

namespace App\Support\Inventory;

final class PosLineAddons
{
    /** @var array<string, string> */
    public const RD_SERVICE = [
        '1yr_rd' => '1 Yr RD',
        '2yr_rd' => '2 Yr RD',
        '3yr_rd' => '3 Yr RD',
    ];

    /** @var array<string, string> */
    public const WARRANTY = [
        '1yr_warranty' => '1 Yr Warranty',
        '2yr_warranty' => '2 Yr Warranty',
        '3yr_warranty' => '3 Yr Warranty',
    ];

    /** @var array<string, string> */
    public const OTG = [
        'type_c_otg' => 'Type-C OTG',
        'micro_usb_otg' => 'Micro-USB OTG',
    ];

    /**
     * @return array{rd_service: array<string, string>, warranty: array<string, string>, otg: array<string, string>}
     */
    public static function options(): array
    {
        return [
            'rd_service' => self::RD_SERVICE,
            'warranty' => self::WARRANTY,
            'otg' => self::OTG,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $addons
     * @return array{rd_service?: string, warranty?: string, otg?: string}|null
     */
    public static function normalize(?array $addons): ?array
    {
        if ($addons === null) {
            return null;
        }

        $normalized = [];
        foreach (self::options() as $key => $map) {
            $value = $addons[$key] ?? null;
            if (! is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value !== '' && isset($map[$value])) {
                $normalized[$key] = $value;
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    /**
     * @param  array<string, mixed>|null  $addons
     * @return list<string>
     */
    public static function labels(?array $addons): array
    {
        $normalized = self::normalize($addons);
        if ($normalized === null) {
            return [];
        }

        $labels = [];
        foreach (self::options() as $key => $map) {
            if (isset($normalized[$key])) {
                $labels[] = $map[$normalized[$key]];
            }
        }

        return $labels;
    }

    /**
     * @param  array<string, mixed>|null  $addons
     */
    public static function summary(?array $addons): string
    {
        return implode(' · ', self::labels($addons));
    }

    /**
     * @param  array<string, mixed>|null  $addons
     */
    public static function signature(?array $addons): string
    {
        $normalized = self::normalize($addons);
        if ($normalized === null) {
            return '';
        }

        return ($normalized['rd_service'] ?? '')
            .'|'.($normalized['warranty'] ?? '')
            .'|'.($normalized['otg'] ?? '');
    }
}
