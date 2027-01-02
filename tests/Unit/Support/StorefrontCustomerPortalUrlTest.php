<?php

namespace Tests\Unit\Support;

use App\Enums\StatutoryInvoiceChannel;
use App\Support\StorefrontCustomerPortalUrl;
use Tests\TestCase;

class StorefrontCustomerPortalUrlTest extends TestCase
{
    public function test_login_url_falls_back_when_spoke_base_is_loopback(): void
    {
        config(['order_lookup.spokes.radiumbox_com.base_url' => 'https://127.0.0.1']);

        $this->assertSame(
            'https://radiumbox.com/login',
            StorefrontCustomerPortalUrl::loginUrl(StatutoryInvoiceChannel::RadiumBoxCom),
        );
    }

    public function test_login_url_falls_back_for_localhost_http_and_private_ips(): void
    {
        config(['order_lookup.spokes.rdservice_in.base_url' => 'http://rdservice.in']);
        $this->assertSame(
            'https://rdservice.in/login',
            StorefrontCustomerPortalUrl::loginUrl(StatutoryInvoiceChannel::RdServiceIn),
        );

        config(['order_lookup.spokes.rdservice_net.base_url' => 'https://localhost']);
        $this->assertSame(
            'https://rdservice.net/login',
            StorefrontCustomerPortalUrl::loginUrl(StatutoryInvoiceChannel::RdServiceNet),
        );

        config(['order_lookup.spokes.radiumbox_com.base_url' => 'https://192.168.0.10']);
        $this->assertSame(
            'https://radiumbox.com/login',
            StorefrontCustomerPortalUrl::loginUrl(StatutoryInvoiceChannel::RadiumBoxCom),
        );
    }

    public function test_login_url_uses_public_https_spoke_base_when_configured(): void
    {
        config(['order_lookup.spokes.radiumbox_com.base_url' => 'https://shop.radiumbox.com']);

        $this->assertSame(
            'https://shop.radiumbox.com/login',
            StorefrontCustomerPortalUrl::loginUrl(StatutoryInvoiceChannel::RadiumBoxCom),
        );
    }
}