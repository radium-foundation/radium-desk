<?php

namespace App\Services\OutgoingEmail;

use App\Models\User;

class OutgoingEmailInboxSignatureService
{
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

        return rtrim($bodyHtml).$this->htmlSignatureBlock($this->agentNameForSignature($user));
    }

    public function bodyAlreadyHasSignature(string $bodyHtml): bool
    {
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
        $logoUrl = htmlspecialchars(
            rtrim((string) config('app.url'), '/').'/brand/logo.png',
            ENT_QUOTES,
            'UTF-8',
        );
        $mobile = htmlspecialchars(self::MOBILE_DISPLAY, ENT_QUOTES, 'UTF-8');
        $telHref = htmlspecialchars('tel:'.self::MOBILE_TEL, ENT_QUOTES, 'UTF-8');
        $webUrl = htmlspecialchars(self::WEB_URL, ENT_QUOTES, 'UTF-8');
        $webLabel = htmlspecialchars(self::WEB_LABEL, ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars(self::EMAIL, ENT_QUOTES, 'UTF-8');
        $address = htmlspecialchars(self::ADDRESS, ENT_QUOTES, 'UTF-8');

        $identity = '';
        if ($agentName !== null) {
            $identity .= '<span style="color:#6b7280;font-weight:600;">'
                .htmlspecialchars($agentName, ENT_QUOTES, 'UTF-8')
                .',</span> ';
        }
        $identity .= '<span style="color:#4b5563;font-weight:600;">'.self::ROLE_LINE.'</span>';

        $lines = [
            $identity,
            '<strong style="color:#111827;font-size:14px;">'.self::COMPANY_LINE.'</strong>',
            '<span style="color:#e11d48;font-weight:600;">m:</span> <a href="'.$telHref.'" style="color:#111827;text-decoration:none;">'.$mobile.'</a>',
            '<span style="color:#e11d48;font-weight:600;">w:</span> <a href="'.$webUrl.'" style="color:#111827;text-decoration:underline;">'.$webLabel.'</a> &nbsp;<span style="color:#e11d48;font-weight:600;">e:</span> <a href="mailto:'.$email.'" style="color:#111827;text-decoration:underline;">'.$email.'</a>',
            '<span style="color:#e11d48;font-weight:600;">a:</span> <span style="color:#111827;">'.$address.'</span>',
        ];

        $rightCell = '<td valign="middle" style="font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.55;color:#111827;">'
            .implode("<br>\n", $lines)
            .'</td>';

        $inner = '<table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">'
            .'<tr>'
            .'<td valign="middle"><img src="'.$logoUrl.'" width="78" alt="Radium Box" style="display:block;border:0;"></td>'
            .'<td width="14" style="width:14px;font-size:1px;line-height:1px;">&nbsp;</td>'
            .'<td width="3" bgcolor="#e11d48" style="width:3px;background-color:#e11d48;font-size:1px;line-height:1px;">&nbsp;</td>'
            .'<td width="14" style="width:14px;font-size:1px;line-height:1px;">&nbsp;</td>'
            .$rightCell
            .'</tr>'
            .'</table>';

        return '<table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin-top:16px;">'
            .'<tr><td style="border-top:1px solid #d1d5db;border-bottom:1px solid #d1d5db;padding:12px 0;">'
            .$inner
            .'</td></tr></table>';
    }
}
