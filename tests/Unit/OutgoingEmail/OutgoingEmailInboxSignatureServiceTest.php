<?php

namespace Tests\Unit\OutgoingEmail;

use App\Models\User;
use App\Services\IncomingEmail\EmailInboxMessageHtmlService;
use App\Services\OutgoingEmail\OutgoingEmailInboxSignatureService;
use Tests\TestCase;

class OutgoingEmailInboxSignatureServiceTest extends TestCase
{
    public function test_signature_is_a_gmail_safe_table_with_hosted_png_logo(): void
    {
        config([
            'app.url' => 'https://desk.example.test/',
            'inbound_email.inbox.signature_enabled' => true,
        ]);

        $html = app(OutgoingEmailInboxSignatureService::class)->appendToBodyHtml(
            '<p>Hello</p>',
            new User(['name' => 'Asha Patel']),
        );

        $this->assertStringContainsString('<table cellpadding="0" cellspacing="0" border="0"', $html);
        $this->assertStringContainsString('border-top:1px solid #d1d5db;border-bottom:1px solid #d1d5db;', $html);
        $this->assertStringContainsString('src="https://desk.example.test/brand/logo.png"', $html);
        $this->assertStringContainsString('width="78"', $html);
        $this->assertStringContainsString('alt="Radium Box"', $html);
        $this->assertStringContainsString('style="display:block;border:0;"', $html);
        $this->assertStringContainsString('style="width:14px;font-size:1px;line-height:1px;"', $html);
        $this->assertStringContainsString('style="width:3px;background-color:#e11d48;font-size:1px;line-height:1px;"', $html);
        $this->assertStringContainsString('font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.55;color:#111827;', $html);
        $this->assertStringContainsString('<span style="color:#6b7280;font-weight:600;">Asha Patel,</span>', $html);
        $this->assertStringContainsString('<span style="color:#4b5563;font-weight:600;">Customer Service</span>', $html);
        $this->assertStringContainsString('<strong style="color:#111827;font-size:14px;">Radium Company</strong>', $html);
        $this->assertStringContainsString('href="tel:+918434384343"', $html);
        $this->assertStringContainsString('+91 84343 84343', $html);
        $this->assertStringContainsString('href="https://www.radiumbox.com"', $html);
        $this->assertStringContainsString('href="mailto:mail@radiumbox.com"', $html);
        $this->assertStringContainsString('40G, Harmony Mall, Goregaon (W), Mumbai, 400104', $html);
        $this->assertStringNotContainsString('48435 03425', $html);
        $this->assertStringNotContainsString('Phil Technologies (P) Limited', $html);
        $this->assertStringNotContainsString('>--</p>', $html);
        $this->assertStringNotContainsString('data:', $html);
        $this->assertStringNotContainsString('.svg', $html);
        $this->assertStringNotContainsString('cid:', $html);

        $plain = app(EmailInboxMessageHtmlService::class)->htmlToPlainText($html);
        $this->assertNotNull($plain);
        $this->assertStringContainsString('Customer Service', $plain);
        $this->assertStringContainsString('Radium Company', $plain);
        $this->assertStringNotContainsString('ServiceRadium', $plain);
        $this->assertStringNotContainsString('Companym:', $plain);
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
        $this->assertStringNotContainsString('color:#6b7280;font-weight:600;">,</span>', $html);
        $this->assertStringContainsString('Customer Service', $html);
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
        $this->assertStringNotContainsString('/brand/logo.png', $kept);
    }

    public function test_disabled_signature_is_not_appended(): void
    {
        config(['inbound_email.inbox.signature_enabled' => false]);
        $service = app(OutgoingEmailInboxSignatureService::class);

        $this->assertSame('', $service->composerPreviewLine(new User(['name' => 'Asha'])));
        $this->assertSame('<p>Hello</p>', $service->appendToBodyHtml('<p>Hello</p>', new User(['name' => 'Asha'])));
    }
}
