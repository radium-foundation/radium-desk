<?php

namespace App\Services\Mail;

use App\Models\EmailSuppression;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class MailDomainMxGuardService
{
    public function __construct(
        private readonly EmailSuppressionService $emailSuppressionService,
    ) {}

    public function maybeSuppressDeadDomain(string $email): ?EmailSuppression
    {
        if (! (bool) config('mail.nxdomain_guard_enabled', true)) {
            return null;
        }

        $normalized = $this->emailSuppressionService->normalizeEmail($email);
        if ($normalized === '' || $this->emailSuppressionService->isExemptRecipient($normalized)) {
            return null;
        }

        $domain = $this->extractDomain($normalized);
        if ($domain === null) {
            return null;
        }

        $verdict = Cache::remember(
            "mail_domain_mx:{$domain}",
            now()->addHours(24),
            fn (): string => $this->resolveDomainMailabilityVerdict($domain),
        );

        if ($verdict !== 'dead') {
            return null;
        }

        return $this->emailSuppressionService->recordNxdomainSuppression(
            $normalized,
            'Domain has no MX or A records (NXDOMAIN guard).',
        );
    }

    private function extractDomain(string $email): ?string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return null;
        }

        $domain = strtolower(trim($parts[1]));

        return $domain !== '' ? $domain : null;
    }

    /**
     * @return 'live'|'dead'|'unknown'
     */
    private function resolveDomainMailabilityVerdict(string $domain): string
    {
        try {
            if ($this->domainHasMailOrAddressRecords($domain)) {
                return 'live';
            }

            if ($this->domainDefinitelyMissing($domain)) {
                return 'dead';
            }
        } catch (Throwable) {
            return 'unknown';
        }

        return 'unknown';
    }

    private function domainHasMailOrAddressRecords(string $domain): bool
    {
        if (@checkdnsrr($domain, 'MX')) {
            return true;
        }

        if (@checkdnsrr($domain, 'A')) {
            return true;
        }

        if (@checkdnsrr($domain, 'AAAA')) {
            return true;
        }

        $records = @dns_get_record($domain, DNS_MX | DNS_A | DNS_AAAA);
        if (is_array($records) && $records !== []) {
            return true;
        }

        return false;
    }

    private function domainDefinitelyMissing(string $domain): bool
    {
        $records = @dns_get_record($domain, DNS_ANY);
        if ($records === false) {
            $host = @gethostbyname($domain);
            if (is_string($host) && $host !== $domain) {
                return false;
            }

            return true;
        }

        return $records === [];
    }
}