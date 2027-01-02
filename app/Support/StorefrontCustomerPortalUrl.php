<?php

namespace App\Support;

use App\Enums\StatutoryInvoiceChannel;

final class StorefrontCustomerPortalUrl
{
    public static function loginUrl(?StatutoryInvoiceChannel $channel = null): string
    {
        $base = self::baseUrl($channel);

        return $base.'/login';
    }

    public static function loginUrlForOrderId(?string $orderId): string
    {
        return self::loginUrl(self::channelForOrderId($orderId));
    }

    public static function channelForOrderId(?string $orderId): ?StatutoryInvoiceChannel
    {
        $owner = BusinessOrderId::owner($orderId);

        return match ($owner) {
            'rdservice.in' => StatutoryInvoiceChannel::RdServiceIn,
            'rdservice.net' => StatutoryInvoiceChannel::RdServiceNet,
            'radiumbox.com' => StatutoryInvoiceChannel::RadiumBoxCom,
            default => null,
        };
    }

    public static function baseUrl(?StatutoryInvoiceChannel $channel = null): string
    {
        $spoke = match ($channel) {
            StatutoryInvoiceChannel::RdServiceIn => 'rdservice_in',
            StatutoryInvoiceChannel::RdServiceNet => 'rdservice_net',
            default => 'radiumbox_com',
        };

        $configured = rtrim((string) config('order_lookup.spokes.'.$spoke.'.base_url', ''), '/');
        if ($configured !== '' && self::isUsablePublicHttpsBaseUrl($configured)) {
            return $configured;
        }

        return self::defaultPublicBaseUrlForSpoke($spoke);
    }

    private static function defaultPublicBaseUrlForSpoke(string $spoke): string
    {
        return match ($spoke) {
            'rdservice_in' => 'https://rdservice.in',
            'rdservice_net' => 'https://rdservice.net',
            default => 'https://radiumbox.com',
        };
    }

    private static function isUsablePublicHttpsBaseUrl(string $url): bool
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        $hostLower = strtolower($host);
        if (in_array($hostLower, ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) !== false;
        }

        return true;
    }
}
