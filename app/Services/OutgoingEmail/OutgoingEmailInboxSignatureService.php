<?php

namespace App\Services\OutgoingEmail;

use App\Models\User;

class OutgoingEmailInboxSignatureService
{
    private const LEGACY_BRAND_LINE = 'Radium Box Support';

    private const COMPANY_LINE = 'Phil Technologies (P) Limited';

    private const TEAM_LINE_PREFIX = 'Radium Box,';

    private const TEAM_LINE_SUFFIX = 'Team';

    private const ROLE_LINE = '(Customer Service)';

    private const MOBILE_PRIMARY = '+91 970 200 4343';

    private const MOBILE_SECONDARY = '+91 48435 03425';

    private const WEB_URL = 'https://www.radiumbox.com';

    private const WEB_LABEL = 'www.radiumbox.com';

    private const EMAIL = 'mail@radiumbox.com';

    private const ADDRESS = '40GF, Harmony Mall, Goregaon (W) Mumbai, 400104';

    private const ACCENT = '#e11d48';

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

        return 'Auto-signature: '.$agentPart.' · '.self::COMPANY_LINE;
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
        $mobilePrimary = htmlspecialchars(self::MOBILE_PRIMARY, ENT_QUOTES, 'UTF-8');
        $mobileSecondary = htmlspecialchars(self::MOBILE_SECONDARY, ENT_QUOTES, 'UTF-8');
        $webUrl = htmlspecialchars(self::WEB_URL, ENT_QUOTES, 'UTF-8');
        $webLabel = htmlspecialchars(self::WEB_LABEL, ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars(self::EMAIL, ENT_QUOTES, 'UTF-8');
        $address = htmlspecialchars(self::ADDRESS, ENT_QUOTES, 'UTF-8');
        $accent = self::ACCENT;

        $agentBlock = '';
        if ($agentName !== null) {
            $agentBlock .= '<div style="color: #111827; font-size: 14px; font-weight: 600;">'
                .htmlspecialchars($agentName, ENT_QUOTES, 'UTF-8').'</div>';
        }
        $agentBlock .= '<div style="color: #6b7280; font-size: 13px; margin-top: 2px;">'.self::ROLE_LINE.'</div>';
        $agentBlock .= '<div style="border-bottom: 1px solid #d1d5db; padding-bottom: 8px; margin-bottom: 12px; margin-top: 10px;"></div>';

        $companyBlock = '<div style="border-left: 3px solid '.$accent.'; padding-left: 12px; font-size: 13px; line-height: 1.5;">';
        $companyBlock .= '<div style="margin: 0 0 4px;">'
            .'<span style="color: #6b7280;">'.self::TEAM_LINE_PREFIX.'</span> '
            .'<span style="color: #374151;">'.self::TEAM_LINE_SUFFIX.'</span></div>';
        $companyBlock .= '<div style="color: #111827; font-weight: 600; margin: 0 0 8px;">'.self::COMPANY_LINE.'</div>';
        $companyBlock .= '<div style="margin: 0 0 4px;"><span style="color: '.$accent.';">m:</span> '
            .'<span style="color: #374151;">'.$mobilePrimary.' / '.$mobileSecondary.'</span></div>';
        $companyBlock .= '<div style="margin: 0 0 4px;"><span style="color: '.$accent.';">w:</span> '
            .'<a href="'.$webUrl.'" style="color: #374151; text-decoration: underline;">'.$webLabel.'</a>'
            .'&nbsp;<span style="color: '.$accent.';">e:</span> '
            .'<a href="mailto:'.$email.'" style="color: #374151; text-decoration: underline;">'.$email.'</a></div>';
        $companyBlock .= '<div style="margin: 0;"><span style="color: '.$accent.';">a:</span> '
            .'<span style="color: #374151;">'.$address.'</span></div>';
        $companyBlock .= '</div>';

        return '<p style="margin: 16px 0 0; color: #6b7280; font-size: 13px; line-height: 1.5;">--</p>'
            .'<div style="margin-top: 12px; color: #374151;">'.$agentBlock.$companyBlock.'</div>';
    }
}