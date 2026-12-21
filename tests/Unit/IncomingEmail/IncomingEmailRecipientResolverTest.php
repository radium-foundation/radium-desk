<?php

namespace Tests\Unit\IncomingEmail;

use App\Services\IncomingEmail\IncomingEmailRecipientResolver;
use Tests\TestCase;

class IncomingEmailRecipientResolverTest extends TestCase
{
    private IncomingEmailRecipientResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = app(IncomingEmailRecipientResolver::class);
    }

    public function test_detects_direct_to_when_mailbox_is_in_to(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'to' => 'Support Desk <support@radiumbox.com>',
                'cc' => 'OEM Team <oem@partner.example>',
            ],
            ['support@radiumbox.com', 'oem@partner.example'],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_TO, $resolved['recipient_role']);
        $this->assertSame('Direct (To)', $resolved['recipient_role_label']);
        $this->assertSame('support@radiumbox.com', $resolved['to_recipients'][0]['email']);
        $this->assertSame('Support Desk', $resolved['to_recipients'][0]['name']);
        $this->assertSame('oem@partner.example', $resolved['cc_recipients'][0]['email']);
    }

    public function test_detects_in_cc_when_oem_is_in_to_and_mailbox_is_in_cc(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'to' => '"Dileep, OEM Support" <oem@partner.example>',
                'cc' => 'Radium Support <SUPPORT@radiumbox.com>, Accounts <accounts@radiumbox.com>',
            ],
            ['oem@partner.example', 'support@radiumbox.com', 'accounts@radiumbox.com'],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_CC, $resolved['recipient_role']);
        $this->assertSame('In CC', $resolved['recipient_role_label']);
        $this->assertSame('oem@partner.example', $resolved['to_recipients'][0]['email']);
        $this->assertSame('Dileep, OEM Support', $resolved['to_recipients'][0]['name']);
        $this->assertSame(['support@radiumbox.com', 'accounts@radiumbox.com'], array_column($resolved['cc_recipients'], 'email'));
    }

    public function test_detects_in_bcc_when_mailbox_is_in_neither_to_nor_cc(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'to' => 'Customer <buyer@example.com>',
                'cc' => 'OEM <oem@partner.example>',
            ],
            ['buyer@example.com', 'oem@partner.example'],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_BCC, $resolved['recipient_role']);
        $this->assertSame('In BCC', $resolved['recipient_role_label']);
        $this->assertSame('buyer@example.com', $resolved['to_recipients'][0]['email']);
        $this->assertSame('oem@partner.example', $resolved['cc_recipients'][0]['email']);
    }

    public function test_falls_back_to_to_emails_and_handles_empty_or_malformed_headers(): void
    {
        $fallback = $this->resolver->resolveFromParts(
            [],
            ['support@radiumbox.com', 'not-an-email', ''],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_TO, $fallback['recipient_role']);
        $this->assertSame(['support@radiumbox.com'], array_column($fallback['to_recipients'], 'email'));
        $this->assertSame([], $fallback['cc_recipients']);

        $malformed = $this->resolver->resolveFromParts(
            [
                'to' => '<<<>>>, not-an-email, "Broken Name"',
                'cc' => 'also-bad',
            ],
            [],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_UNKNOWN, $malformed['recipient_role']);
        $this->assertNull($malformed['recipient_role_label']);
        $this->assertSame([], $malformed['to_recipients']);
        $this->assertSame([], $malformed['cc_recipients']);

        $empty = $this->resolver->resolveFromParts(
            ['to' => '', 'cc' => ''],
            [],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_UNKNOWN, $empty['recipient_role']);
        $this->assertNull($empty['recipient_role_label']);
    }

    public function test_does_not_treat_merged_cc_addresses_as_to_when_to_header_is_missing(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'cc' => 'support@radiumbox.com',
            ],
            ['oem@partner.example', 'support@radiumbox.com'],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_CC, $resolved['recipient_role']);
        $this->assertSame(['oem@partner.example'], array_column($resolved['to_recipients'], 'email'));
        $this->assertSame(['support@radiumbox.com'], array_column($resolved['cc_recipients'], 'email'));
    }

    public function test_company_alias_in_to_counts_as_direct_when_mailbox_is_primary_sync_address(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'to' => 'Radium Support <support@radiumbox.com>',
            ],
            ['support@radiumbox.com'],
            'mail@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_TO, $resolved['recipient_role']);
        $this->assertSame('Direct (To)', $resolved['recipient_role_label']);
        $this->assertSame('support@radiumbox.com', $resolved['to_recipients'][0]['email']);
    }

    public function test_sister_company_domain_alias_in_to_counts_as_direct(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'to' => 'RD Service <support@rdservice.in>',
            ],
            ['support@rdservice.in'],
            'mail@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_TO, $resolved['recipient_role']);
        $this->assertSame('support@rdservice.in', $resolved['to_recipients'][0]['email']);
    }

    public function test_company_alias_in_cc_when_sync_mailbox_is_sibling_address(): void
    {
        $resolved = $this->resolver->resolveFromParts(
            [
                'to' => 'OEM <oem@partner.example>',
                'cc' => 'Agents <shubhanshi@radiumbox.com>, Sync <mail@radiumbox.com>',
            ],
            ['oem@partner.example', 'shubhanshi@radiumbox.com', 'mail@radiumbox.com'],
            'support@radiumbox.com',
        );

        $this->assertSame(IncomingEmailRecipientResolver::ROLE_CC, $resolved['recipient_role']);
        $this->assertSame('In CC', $resolved['recipient_role_label']);
    }
}
