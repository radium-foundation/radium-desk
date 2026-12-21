<?php

namespace Tests\Unit\OutgoingEmail;

use App\Models\User;
use App\Services\IncomingEmail\EmailInboxMessageHtmlService;
use App\Services\OutgoingEmail\OutgoingEmailInboxSignatureService;
use Tests\TestCase;

class OutgoingEmailInboxSignatureServiceTest extends TestCase
{
    public function test_signature_is_lightweight_inline_css_without_remote_images(): void
    {
        config([
            'app.url' => 'https://desk.example.test/',
            'inbound_email.inbox.signature_enabled' => true,
        ]);

        $html = app(OutgoingEmailInboxSignatureService::class)->appendToBodyHtml(
            '<p>Hello</p>',
            new User(['name' => 'Asha Patel']),
        );

        $this->assertStringContainsString(OutgoingEmailInboxSignatureService::HTML_MARKER, $html);
        $this->assertStringContainsString('border-top:1px solid #e5e7eb;margin-top:16px;padding-top:10px;font-size:12px;line-height:1.5;color:#64748b;', $html);
        $this->assertStringContainsString('<strong style="color:#1e293b;font-weight:600;">Asha Patel</strong> · Customer Service, Radium Company', $html);
        $this->assertStringContainsString('href="tel:+918434384343"', $html);
        $this->assertStringContainsString('+91 84343 84343', $html);
        $this->assertStringContainsString('href="https://www.radiumbox.com"', $html);
        $this->assertStringContainsString('href="mailto:mail@radiumbox.com"', $html);
        $this->assertStringContainsString('40G, Harmony Mall, Goregaon (W), Mumbai, 400104', $html);
        $this->assertStringNotContainsString('48435 03425', $html);
        $this->assertStringNotContainsString('Phil Technologies (P) Limited', $html);
        $this->assertStringNotContainsString('/brand/logo.png', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('data:', $html);
        $this->assertStringNotContainsString('.svg', $html);
        $this->assertStringNotContainsString('cid:', $html);
        $this->assertStringNotContainsString('HelloAsha', $html);
        $this->assertMatchesRegularExpression('/<\/p>\s*'.preg_quote(OutgoingEmailInboxSignatureService::HTML_MARKER, '/').'/', $html);

        $plain = app(OutgoingEmailInboxSignatureService::class)->plainTextFromHtml($html);
        $this->assertStringContainsString("Hello\n\n--\n", $plain);
        $this->assertStringContainsString('Asha Patel · Customer Service, Radium Company', $plain);
        $this->assertStringContainsString('Customer Service', $plain);
        $this->assertStringContainsString('Radium Company', $plain);
        $this->assertStringNotContainsString('HelloAsha', $plain);
        $this->assertStringNotContainsString('ServiceRadium', $plain);
        $this->assertStringNotContainsString('Companym:', $plain);

        $legacyPlain = app(EmailInboxMessageHtmlService::class)->htmlToPlainText($html);
        $this->assertNotNull($legacyPlain);
        $this->assertStringContainsString('Customer Service', $legacyPlain);
        $this->assertStringContainsString('Radium Company', $legacyPlain);
    }

    public function test_plain_text_body_without_block_tags_is_separated_from_signature(): void
    {
        config(['inbound_email.inbox.signature_enabled' => true]);
        $service = app(OutgoingEmailInboxSignatureService::class);

        $html = $service->appendToBodyHtml('We will assist you shortly.', new User(['name' => 'Asha Patel']));
        $plain = $service->plainTextFromHtml($html);

        $this->assertStringContainsString('<br>', $html);
        $this->assertStringContainsString("We will assist you shortly.\n\n--\n", $plain);
        $this->assertStringNotContainsString('shortly.Asha', $plain);
        $this->assertStringNotContainsString('shortly. Asha Patel', str_replace("\n", ' ', $plain));
    }

    public function test_preview_and_blank_name_omit_the_agent_gracefully(): void
    {
        config(['inbound_email.inbox.signature_enabled' => true]);
        $service = app(OutgoingEmailInboxSignatureService::class);

        $this->assertSame(
            'Auto-signature: Asha Patel, Customer Service · Radium Company',
            $service->composerPreviewLine(new User(['name' => 'Asha Patel'])),
        );
        $this->assertSame(
            'Auto-signature: Customer Service · Radium Company',
            $service->composerPreviewLine(new User(['name' => '   '])),
        );

        $html = $service->appendToBodyHtml('<p>Hello</p>', new User(['name' => '']));
        $this->assertStringNotContainsString('>,</span>', $html);
        $this->assertStringContainsString('Customer Service, Radium Company', $html);
        $this->assertStringContainsString('&lt;b&gt;Asha&lt;/b&gt;', $service->appendToBodyHtml(
            '<p>Hello</p>',
            new User(['name' => '<b>Asha</b>']),
        ));
    }

    public function test_duplicate_detection_recognizes_new_and_legacy_signatures(): void
    {
        config(['inbound_email.inbox.signature_enabled' => true]);
        $service = app(OutgoingEmailInboxSignatureService::class);

        $this->assertTrue($service->bodyAlreadyHasSignature('<p>Thanks</p><div>Radium Company</div>'));
        $this->assertTrue($service->bodyAlreadyHasSignature('<p>Thanks</p><div>Phil Technologies (P) Limited</div>'));
        $this->assertTrue($service->bodyAlreadyHasSignature('<p>Thanks</p>Radium Box Support'));
        $this->assertFalse($service->bodyAlreadyHasSignature('<p>Thanks for writing in.</p>'));

        $kept = $service->appendToBodyHtml('<p>Cheers</p><div>Radium Company</div>', new User(['name' => 'Asha']));
        $this->assertStringNotContainsString('tel:+918434384343', $kept);
        $this->assertStringNotContainsString(OutgoingEmailInboxSignatureService::HTML_MARKER, $kept);
    }

    public function test_disabled_signature_is_not_appended(): void
    {
        config(['inbound_email.inbox.signature_enabled' => false]);
        $service = app(OutgoingEmailInboxSignatureService::class);

        $this->assertSame('', $service->composerPreviewLine(new User(['name' => 'Asha'])));
        $this->assertSame('<p>Hello</p>', $service->appendToBodyHtml('<p>Hello</p>', new User(['name' => 'Asha'])));
    }

    public function test_outbound_bubble_splitter_separates_new_and_legacy_signatures(): void
    {
        $presenter = app(EmailInboxMessageHtmlService::class);

        $fresh = $presenter->splitOutboundSignature("We will assist you shortly.\n\n--\nAsha Patel · Customer Service, Radium Company\n+91 84343 84343");
        $this->assertSame('We will assist you shortly.', $fresh['body']);
        $this->assertStringContainsString('Asha Patel · Customer Service, Radium Company', (string) $fresh['signature']);

        $legacy = $presenter->splitOutboundSignature("We will assist you shortly.\nAsha Patel,\nCustomer Service\nRadium Company\nm: +91 84343 84343");
        $this->assertSame('We will assist you shortly.', $legacy['body']);
        $this->assertStringContainsString('Radium Company', (string) $legacy['signature']);

        $glued = $presenter->splitOutboundSignature('We will assist you shortly.Asha Patel, Customer ServiceRadium Company +91 84343 84343');
        $this->assertSame('We will assist you shortly.', $glued['body']);
        $this->assertStringContainsString('Customer Service', (string) $glued['signature']);
    }
}
