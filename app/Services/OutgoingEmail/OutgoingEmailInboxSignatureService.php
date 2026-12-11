<?php

namespace App\Services\OutgoingEmail;

use App\Models\User;

class OutgoingEmailInboxSignatureService
{
    private const LEGACY_BRAND_LINE = 'Radium Box Support';

    private const COMPANY_LINE = 'Phil Technologies (P) Limited';

    private const TEAM_LINE = 'Radium Box, Team';

    private const ROLE_LINE = '(Customer Service)';

    private const MOBILE_PRIMARY = '+91 970 200 4343';

    private const MOBILE_SECONDARY = '+91 48435 03425';

    private const WEB_URL = 'https://www.radiumbox.com';

    private const WEB_LABEL = 'www.radiumbox.com';

    private const EMAIL = 'mail@radiumbox.com';

    private const ADDRESS = '40GF, Harmony Mall, Goregaon (W) Mumbai, 400104';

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
            ? $name.' '.self::ROLE_LINE
            : self::ROLE_LINE;

        return 'Auto-signature: '.$agentPart.' · '.self::TEAM_LINE.' · '.self::COMPANY_LINE
            .' · '.self::MOBILE_PRIMARY;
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

        if (preg_match('/'.preg_quote(self::COMPANY_LINE, '/').'\s*$/u', $text) === 1) {
            return true;
        }

        return preg_match('/'.preg_quote(self::LEGACY_BRAND_LINE, '/').'\s*$/u', $text) === 1;
    }

    /**
     * @return non-empty-string|null
     */
    private function agentNameForSignature(User $user): ?string
    {
        $name = trim((string) $user->name);

        return $name !== '' ? $name : null;
    }

    private function htmlSignatureBlock(?string $agentName): string
    {
        $style = 'border-top: 1px solid #e2e8f0; margin-top: 16px; padding-top: 12px; color: #475569; font-size: 13px; line-height: 1.5;';
        $mobilePrimary = htmlspecialchars(self::MOBILE_PRIMARY, ENT_QUOTES, 'UTF-8');
        $mobileSecondary = htmlspecialchars(self::MOBILE_SECONDARY, ENT_QUOTES, 'UTF-8');
        $webUrl = htmlspecialchars(self::WEB_URL, ENT_QUOTES, 'UTF-8');
        $webLabel = htmlspecialchars(self::WEB_LABEL, ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars(self::EMAIL, ENT_QUOTES, 'UTF-8');
        $address = htmlspecialchars(self::ADDRESS, ENT_QUOTES, 'UTF-8');

        $lines = '';
        if ($agentName !== null) {
            $lines .= htmlspecialchars($agentName, ENT_QUOTES, 'UTF-8').'<br>';
        }
        $lines .= self::ROLE_LINE.'<br><br>';
        $lines .= self::TEAM_LINE.'<br>';
        $lines .= self::COMPANY_LINE.'<br>';
        $lines .= 'm: <a href="tel:+919702004343" style="color: #475569;">'.$mobilePrimary.'</a>'
            .' / <a href="tel:+914843503425" style="color: #475569;">'.$mobileSecondary.'</a><br>';
        $lines .= 'w: <a href="'.$webUrl.'" style="color: #475569;">'.$webLabel.'</a>'
            .'&nbsp; e: <a href="mailto:'.$email.'" style="color: #475569;">'.$email.'</a><br>';
        $lines .= 'a: '.$address;

        return '<p style="margin: 16px 0 0; color: #475569; font-size: 13px; line-height: 1.5;">--</p>'
            .'<div style="'.$style.'">'.$lines.'</div>';
    }
}