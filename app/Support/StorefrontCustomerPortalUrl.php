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
        if ($configured !== '') {
            return $configured;
        }

        return match ($spoke) {
            'rdservice_in' => 'https://rdservice.in',
            'rdservice_net' => 'https://rdservice.net',
            default => 'https://radiumbox.com',
        };
    }
}
