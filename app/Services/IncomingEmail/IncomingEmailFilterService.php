<?php

namespace App\Services\IncomingEmail;

use App\Models\IncomingEmailMessage;

class IncomingEmailFilterService
{
    /**
     * @return array{ignored: bool, reason: ?string}
     */
    /**
     * High-confidence Gmail label ignores (SPAM, TRASH, PROMOTIONS, SOCIAL).
     *
     * @param  list<string>|array<int, mixed>  $labels
     */
    public function ignoredLabelReason(array $labels): ?string
    {
        return $this->resolveIgnoredLabelReason($labels);
    }

    /**
     * Desk Email Inbox triage badge for bulk / promo mail (not spam, not Needs Reply).
     *
     * @return 'promo'|'update'|null
     */
    public function inboxBulkPromoKind(IncomingEmailMessage $message): ?string
    {
        $labels = array_map(
            static fn (mixed $label): string => strtoupper(trim((string) $label)),
            $message->labels ?? [],
        );

        if (in_array('CATEGORY_UPDATES', $labels, true)) {
            return 'update';
        }

        if (in_array('CATEGORY_PROMOTIONS', $labels, true) || in_array('CATEGORY_SOCIAL', $labels, true)) {
            return 'promo';
        }

        $headers = $this->normalizedHeaders($message->headers ?? []);
        $fromEmail = strtolower(trim((string) $message->from_email));

        if ($this->isBulkPromoHeadersOrSender($headers, $fromEmail)) {
            return 'promo';
        }

        if ($message->status === \App\Enums\IncomingEmailMessageStatus::Ignored) {
            $reason = strtolower((string) $message->ignore_reason);
            if ($reason === 'newsletter_or_marketing') {
                return 'promo';
            }
        }

        return null;
    }

  /**
     * @param  array<string, string>  $headers
     */
    private function isBulkPromoHeadersOrSender(array $headers, string $fromEmail): bool
    {
        if (isset($headers['list-unsubscribe']) || isset($headers['list-id'])) {
            return true;
        }

        if (isset($headers['precedence']) && in_array($headers['precedence'], ['bulk', 'list'], true)) {
            return true;
        }

        if (isset($headers['auto-submitted']) && $headers['auto-submitted'] !== '' && $headers['auto-submitted'] !== 'no') {
            return true;
        }

        $local = str_contains($fromEmail, '@') ? strtolower(explode('@', $fromEmail)[0]) : $fromEmail;

        return (bool) preg_match('/^(no[-_]?reply|noreply|newsletter|marketing|updates?|notifications?)$/', $local);
    }

    public function evaluate(IncomingEmailMessage $message): array
    {
        $labelReason = $this->resolveIgnoredLabelReason($message->labels ?? []);

        if ($labelReason !== null) {
            return ['ignored' => true, 'reason' => $labelReason];
        }

        $fromEmail = strtolower(trim((string) $message->from_email));
        $fromName = strtolower(trim((string) $message->from_name));
        $subject = (string) $message->subject;
        $headers = $this->normalizedHeaders($message->headers ?? []);

        if ($this->isBlockedSender($fromEmail)) {
            return ['ignored' => true, 'reason' => 'blocked_sender'];
        }

        if ($this->isBlockedDomain($fromEmail)) {
            return ['ignored' => true, 'reason' => 'blocked_domain'];
        }

        if ($this->isSystemSender($fromEmail, $fromName)) {
            return ['ignored' => true, 'reason' => 'known_system_email'];
        }

        if ($this->isBounceOrDeliverySubsystem($fromEmail, $fromName, $subject, $headers)) {
            return ['ignored' => true, 'reason' => 'bounce_or_delivery_subsystem'];
        }

        if ($this->isAutoResponder($headers, $subject)) {
            return ['ignored' => true, 'reason' => 'auto_responder'];
        }

        if ($this->isNewsletterOrMarketing($headers, $subject)) {
            return ['ignored' => true, 'reason' => 'newsletter_or_marketing'];
        }

        return ['ignored' => false, 'reason' => null];
    }

    /**
     * @param  list<string>|array<int, mixed>  $labels
     */
    /**
     * @param  list<string>|array<int, mixed>  $labels
     */
    private function resolveIgnoredLabelReason(array $labels): ?string
    {
        $ignored = array_map('strtoupper', config('inbound_email.ignored_labels', []));
        $normalized = array_map(
            fn (mixed $label): string => strtoupper(trim((string) $label)),
            $labels,
        );

        foreach ($normalized as $label) {
            if (in_array($label, $ignored, true)) {
                return match ($label) {
                    'SPAM' => 'spam',
                    'TRASH' => 'trash',
                    'CATEGORY_PROMOTIONS' => 'promotions',
                    'CATEGORY_SOCIAL' => 'social',
                    default => 'ignored_label:'.$label,
                };
            }
        }

        return null;
    }

    private function isBlockedSender(string $fromEmail): bool
    {
        $blocked = array_map('strtolower', config('inbound_email.blocked_senders', []));

        return in_array($fromEmail, $blocked, true);
    }

    private function isBlockedDomain(string $fromEmail): bool
    {
        $domain = $this->emailDomain($fromEmail);
        $blockedDomains = array_map('strtolower', config('inbound_email.blocked_domains', []));

        return $domain !== null && in_array($domain, $blockedDomains, true);
    }

    private function emailDomain(string $email): ?string
    {
        $parts = explode('@', $email);

        if (count($parts) !== 2 || $parts[1] === '') {
            return null;
        }

        return strtolower($parts[1]);
    }

    private function isSystemSender(string $fromEmail, string $fromName): bool
    {
        foreach (config('inbound_email.system_sender_patterns', []) as $pattern) {
            if ($pattern !== '' && str_contains($fromEmail, strtolower((string) $pattern))) {
                return true;
            }
        }

        foreach (config('inbound_email.system_from_names', []) as $name) {
            if ($name !== '' && str_contains($fromName, strtolower((string) $name))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function isBounceOrDeliverySubsystem(
        string $fromEmail,
        string $fromName,
        string $subject,
        array $headers,
    ): bool {
        if (str_contains($fromName, 'mail delivery subsystem')
            || str_contains($fromName, 'mail delivery system')
            || str_contains($fromEmail, 'mailer-daemon@')
            || str_contains($fromEmail, 'postmaster@')) {
            return true;
        }

        if (isset($headers['x-failed-recipients']) || isset($headers['diagnostic-code'])) {
            return true;
        }

        return (bool) preg_match('/undeliverable|delivery status notification|mail delivery failed|failure notice/i', $subject);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function isAutoResponder(array $headers, string $subject): bool
    {
        $tokens = config('inbound_email.auto_responder_header_tokens', []);

        foreach ($tokens as $token) {
            $key = strtolower((string) $token);

            if (! isset($headers[$key])) {
                continue;
            }

            $value = strtolower($headers[$key]);

            if ($key === 'auto-submitted' && $value !== '' && $value !== 'no') {
                return true;
            }

            if ($key === 'precedence' && in_array($value, ['bulk', 'junk', 'list'], true)) {
                return true;
            }

            if (in_array($key, ['x-autoreply', 'x-autorespond', 'x-auto-response-suppress'], true)) {
                return true;
            }
        }

        return (bool) preg_match('/^out of office|^automatic reply|^auto[:\s-]*reply/i', $subject);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function isNewsletterOrMarketing(array $headers, string $subject): bool
    {
        if (isset($headers['list-unsubscribe']) || isset($headers['list-id'])) {
            return true;
        }

        foreach (config('inbound_email.ignore_subject_patterns', []) as $pattern) {
            if (is_string($pattern) && @preg_match($pattern, $subject) === 1) {
                if (str_contains($pattern, 'newsletter') || str_contains($pattern, 'unsubscribe')) {
                    return true;
                }
            }
        }

        return (bool) preg_match('/\bnewsletter\b|\bunsubscribe\b/i', $subject);
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, string>
     */
    private function normalizedHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $normalized[strtolower(trim((string) $key))] = strtolower(trim((string) $value));
        }

        return $normalized;
    }
}
