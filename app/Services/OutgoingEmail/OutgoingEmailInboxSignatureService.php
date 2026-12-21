<?php

namespace App\Services\OutgoingEmail;

use App\Models\User;

class OutgoingEmailInboxSignatureService
{
    public const HTML_MARKER = '<!--radium-inbox-signature-->';

    private const LEGACY_BRAND_LINE = 'Radium Box Support';

    private const LEGACY_COMPANY_LINE = 'Phil Technologies (P) Limited';

    private const COMPANY_LINE = 'Radium Company';

    private const ROLE_LINE = 'Customer Service';

    private const MOBILE_DISPLAY = '+91 84343 84343';

    private const MOBILE_TEL = '+918434384343';

    private const WEB_URL = 'https://www.radiumbox.com';

    private const WEB_LABEL = 'www.radiumbox.com';

    private const EMAIL = 'mail@radiumbox.com';

    private const ADDRESS = '40G, Harmony Mall, Goregaon (W), Mumbai, 400104';

    public function enabled(): bool
    {
        return (bool) config('inbound_email.inbox.signature_enabled', true);
    }

    public function composerPreviewLine(User $user): string
    {
        if (! $this->enabled()) {
            return '';
        }

        $name = $this->agentNameForSignature($user);
        $agentPart = $name !== null
            ? $name.', '.self::ROLE_LINE
            : self::ROLE_LINE;

        return 'Auto-signature: '.$agentPart.' · '.self::COMPANY_LINE;
    }

    public function appendToBodyHtml(string $bodyHtml, User $user): string
    {
        if (! $this->enabled() || $this->bodyAlreadyHasSignature($bodyHtml)) {
            return $bodyHtml;
        }

        return $this->ensureBodyBlockSeparation($bodyHtml).$this->htmlSignatureBlock($this->agentNameForSignature($user));
    }

    public function bodyAlreadyHasSignature(string $bodyHtml): bool
    {
        if (str_contains($bodyHtml, self::HTML_MARKER)) {
            return true;
        }

        $text = trim(html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '') {
            return false;
        }

        foreach ([self::COMPANY_LINE, self::LEGACY_COMPANY_LINE, self::LEGACY_BRAND_LINE] as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    public function plainTextFromHtml(string $bodyHtml): string
    {
        $marker = self::HTML_MARKER;
        if (str_contains($bodyHtml, $marker)) {
            [$bodyPart, $signaturePart] = explode($marker, $bodyHtml, 2);
            $bodyPlain = $this->convertHtmlToPlain($bodyPart);
            $signaturePlain = $this->convertHtmlToPlain($signaturePart);
            $plain = rtrim($bodyPlain);
            if ($signaturePlain !== '') {
                $plain = ($plain !== '' ? $plain."\n\n--\n" : "--\n").$signaturePlain;
            }

            return trim($plain);
        }

        return $this->convertHtmlToPlain($bodyHtml);
    }

    /**
     * @return non-empty-string|null
     */
    private function agentNameForSignature(User $user): ?string
    {
        $name = trim((string) $user->name);

        return $name !== '' ? $name : null;
    }

    private function ensureBodyBlockSeparation(string $bodyHtml): string
    {
        $body = rtrim($bodyHtml);
        if ($body === '') {
            return '';
        }

        if (preg_match('/<(?:br\s*\/?|\/(?:p|div|table|blockquote|ul|ol|li|h[1-6]|pre))\s*>$/i', $body) !== 1) {
            $body .= '<br>';
        }

        return $body."\n";
    }

    private function htmlSignatureBlock(?string $agentName): string
    {
        $mobile = htmlspecialchars(self::MOBILE_DISPLAY, ENT_QUOTES, 'UTF-8');
        $telHref = htmlspecialchars('tel:'.self::MOBILE_TEL, ENT_QUOTES, 'UTF-8');
        $webUrl = htmlspecialchars(self::WEB_URL, ENT_QUOTES, 'UTF-8');
        $webLabel = htmlspecialchars(self::WEB_LABEL, ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars(self::EMAIL, ENT_QUOTES, 'UTF-8');
        $address = htmlspecialchars(self::ADDRESS, ENT_QUOTES, 'UTF-8');
        $roleCompany = htmlspecialchars(self::ROLE_LINE.', '.self::COMPANY_LINE, ENT_QUOTES, 'UTF-8');

        if ($agentName !== null) {
            $identity = '<strong style="color:#1e293b;font-weight:600;">'
                .htmlspecialchars($agentName, ENT_QUOTES, 'UTF-8')
                .'</strong> · '.$roleCompany;
        } else {
            $identity = '<strong style="color:#1e293b;font-weight:600;">'.$roleCompany.'</strong>';
        }

        $linkStyle = 'color:#64748b;text-decoration:underline;';
        $lines = [
            $identity,
            '<a href="'.$telHref.'" style="color:#64748b;text-decoration:none;">'.$mobile.'</a>',
            '<a href="'.$webUrl.'" style="'.$linkStyle.'">'.$webLabel.'</a> · <a href="mailto:'.$email.'" style="'.$linkStyle.'">'.$email.'</a>',
            $address,
        ];

        return self::HTML_MARKER
            .'<div style="border-top:1px solid #e5e7eb;margin-top:16px;padding-top:10px;font-size:12px;line-height:1.5;color:#64748b;font-family:Arial,Helvetica,sans-serif;">'
            .implode("<br>\n", $lines)
            .'</div>';
    }

    private function convertHtmlToPlain(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $normalized = preg_replace('/<(br|hr)\s*\/?>/i', "\n", $html) ?? $html;
        $normalized = preg_replace('/<\/(p|div|tr|li|h[1-6]|blockquote|table)>/i', "\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<(p|div|tr|li|h[1-6]|blockquote)\b[^>]*>/i', "\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/(td|th)>/i', ' ', $normalized) ?? $normalized;
        $normalized = str_replace("\xc2\xa0", ' ', $normalized);
        $text = html_entity_decode(strip_tags($normalized), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\r\n|\r/", "\n", $text) ?? $text;
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
