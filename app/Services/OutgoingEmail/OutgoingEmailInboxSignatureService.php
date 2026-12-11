<?php

namespace App\Services\OutgoingEmail;

use App\Models\User;

class OutgoingEmailInboxSignatureService
{
    private const BRAND_LINE = 'Radium Box Support';

    private const SUPPORT_PHONE = '+91 84343 84343';

    private const SUPPORT_URL = 'https://radiumbox.com';

    public function enabled(): bool
    {
        return (bool) config('inbound_email.inbox.signature_enabled', true);
    }

    public function composerPreviewLine(User $user): string
    {
        if (! $this->enabled()) {
            return '';
        }

        $displayName = $this->agentDisplayNameForPreview($user);

        return 'Auto-signature: Warm regards, '.$displayName.' · '.self::BRAND_LINE.' ('.self::SUPPORT_PHONE.')';
    }

    public function appendToBodyHtml(string $bodyHtml, User $user): string
    {
        if (! $this->enabled() || $this->bodyAlreadyHasSignature($bodyHtml)) {
            return $bodyHtml;
        }

        return rtrim($bodyHtml).$this->htmlSignatureBlock($this->agentNameForSignature($user));
    }

    public function bodyAlreadyHasSignature(string $bodyHtml): bool
    {
        $text = trim(html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_match('/'.preg_quote(self::BRAND_LINE, '/').'\s*$/u', $text) === 1;
    }

    /**
     * @return non-empty-string|null
     */
    private function agentNameForSignature(User $user): ?string
    {
        $name = trim((string) $user->name);

        return $name !== '' ? $name : null;
    }

    private function agentDisplayNameForPreview(User $user): string
    {
        $name = trim((string) $user->name);

        return $name !== '' ? $name : self::BRAND_LINE;
    }

    private function htmlSignatureBlock(?string $agentName): string
    {
        $style = 'border-top: 1px solid #e2e8f0; margin-top: 16px; padding-top: 12px; color: #475569; font-size: 13px; line-height: 1.5;';
        $phone = htmlspecialchars(self::SUPPORT_PHONE, ENT_QUOTES, 'UTF-8');
        $url = htmlspecialchars(self::SUPPORT_URL, ENT_QUOTES, 'UTF-8');

        $lines = 'Warm regards,<br>';
        if ($agentName !== null) {
            $lines .= '<strong>'.htmlspecialchars($agentName, ENT_QUOTES, 'UTF-8').'</strong><br>';
        }
        $lines .= self::BRAND_LINE.'<br>';
        $lines .= 'WhatsApp &amp; Support: <a href="tel:+918434384343" style="color: #475569;">'.$phone.'</a>'
            .' · <a href="'.$url.'" style="color: #475569;">radiumbox.com</a>';

        return '<p style="margin: 16px 0 0; color: #475569; font-size: 13px; line-height: 1.5;">--</p>'
            .'<div style="'.$style.'">'.$lines.'</div>';
    }
}