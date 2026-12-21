<?php

namespace App\Services\IncomingEmail;

use App\Models\IncomingEmailMessage;

class IncomingEmailRecipientResolver
{
    public const ROLE_TO = 'to';

    public const ROLE_CC = 'cc';

    public const ROLE_BCC = 'bcc';

    public const ROLE_UNKNOWN = 'unknown';

    /**
     * @return array{
     *     to_recipients: list<array{name: ?string, email: string, display: string}>,
     *     cc_recipients: list<array{name: ?string, email: string, display: string}>,
     *     recipient_role: 'to'|'cc'|'bcc'|'unknown',
     *     recipient_role_label: ?string,
     *     recipient_role_title: ?string,
     *     to_display: string,
     *     cc_display: string
     * }
     */
    public function resolve(IncomingEmailMessage $message): array
    {
        $headers = is_array($message->headers) ? $message->headers : [];

        return $this->resolveFromParts(
            $headers,
            $message->to_emails,
            is_string($message->mailbox) ? $message->mailbox : null,
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array{
     *     to_recipients: list<array{name: ?string, email: string, display: string}>,
     *     cc_recipients: list<array{name: ?string, email: string, display: string}>,
     *     recipient_role: 'to'|'cc'|'bcc'|'unknown',
     *     recipient_role_label: ?string,
     *     recipient_role_title: ?string,
     *     to_display: string,
     *     cc_display: string
     * }
     */
    public function resolveFromParts(array $headers, mixed $toEmailsFallback, ?string $mailbox): array
    {
        $normalizedHeaders = $this->normalizedHeaders($headers);
        $ccRecipients = $this->parseAddressList($normalizedHeaders['cc'] ?? '');
        $toRecipients = $this->parseAddressList($normalizedHeaders['to'] ?? '');

        if ($toRecipients === []) {
            $toRecipients = $this->fallbackToRecipients($toEmailsFallback, $ccRecipients);
        }

        $role = $this->recipientRole($mailbox, $toRecipients, $ccRecipients);

        return [
            'to_recipients' => $toRecipients,
            'cc_recipients' => $ccRecipients,
            'recipient_role' => $role,
            'recipient_role_label' => $this->roleLabel($role),
            'recipient_role_title' => $this->roleTitle($role, $mailbox),
            'to_display' => $this->displayList($toRecipients),
            'cc_display' => $this->displayList($ccRecipients),
        ];
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, string>
     */
    private function normalizedHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $key => $value) {
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }

            $name = strtolower(trim((string) $key));
            if ($name === '' || (! is_string($value) && ! is_numeric($value))) {
                continue;
            }

            $normalized[$name] = trim((string) $value);
        }

        return $normalized;
    }

    /**
     * @return list<array{name: ?string, email: string, display: string}>
     */
    public function parseAddressList(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }

        $parts = preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) ?: [];
        $recipients = [];
        $seen = [];

        foreach ($parts as $part) {
            $parsed = $this->parseAddress((string) $part);
            if ($parsed === null) {
                continue;
            }

            if (isset($seen[$parsed['email']])) {
                continue;
            }

            $seen[$parsed['email']] = true;
            $recipients[] = $parsed;
        }

        return $recipients;
    }

    /**
     * @return array{name: ?string, email: string, display: string}|null
     */
    private function parseAddress(string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $name = null;
        $email = $value;

        if (preg_match('/^(.*)<([^>]+)>$/s', $value, $matches) === 1) {
            $name = trim($matches[1], " \t\"'");
            $email = trim($matches[2]);
        }

        $email = strtolower(trim($email, " \t<>\"'"));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        if ($name === '') {
            $name = null;
        }

        return [
            'name' => $name,
            'email' => $email,
            'display' => $name !== null ? $name.' <'.$email.'>' : $email,
        ];
    }

    /**
     * @param  list<array{name: ?string, email: string, display: string}>  $ccRecipients
     * @return list<array{name: ?string, email: string, display: string}>
     */
    private function fallbackToRecipients(mixed $toEmailsFallback, array $ccRecipients): array
    {
        if (! is_array($toEmailsFallback) || $toEmailsFallback === []) {
            return [];
        }

        $ccEmails = [];
        foreach ($ccRecipients as $recipient) {
            $ccEmails[$recipient['email']] = true;
        }

        $recipients = [];
        $seen = [];

        foreach ($toEmailsFallback as $entry) {
            $email = '';
            $name = null;

            if (is_string($entry) || is_numeric($entry)) {
                $parsed = $this->parseAddress((string) $entry);
                if ($parsed === null) {
                    continue;
                }
                $email = $parsed['email'];
                $name = $parsed['name'];
            } elseif (is_array($entry)) {
                $parsed = $this->parseAddress((string) ($entry['email'] ?? $entry['address'] ?? ''));
                if ($parsed === null) {
                    continue;
                }
                $email = $parsed['email'];
                $rawName = $entry['name'] ?? $parsed['name'];
                $name = is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : $parsed['name'];
            } else {
                continue;
            }

            if (isset($ccEmails[$email]) || isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;
            $recipients[] = [
                'name' => $name,
                'email' => $email,
                'display' => $name !== null ? $name.' <'.$email.'>' : $email,
            ];
        }

        return $recipients;
    }

    /**
     * @param  list<array{name: ?string, email: string, display: string}>  $toRecipients
     * @param  list<array{name: ?string, email: string, display: string}>  $ccRecipients
     * @return 'to'|'cc'|'bcc'|'unknown'
     */
    private function recipientRole(?string $mailbox, array $toRecipients, array $ccRecipients): string
    {
        if ($toRecipients === [] && $ccRecipients === []) {
            return self::ROLE_UNKNOWN;
        }

        $mailbox = strtolower(trim((string) $mailbox));

        if ($mailbox !== '' && $this->containsOurAddress($mailbox, $toRecipients)) {
            return self::ROLE_TO;
        }

        if ($mailbox !== '' && $this->containsOurAddress($mailbox, $ccRecipients)) {
            return self::ROLE_CC;
        }

        return self::ROLE_BCC;
    }

    /**
     * @param  list<array{name: ?string, email: string, display: string}>  $recipients
     */
    private function containsOurAddress(string $mailbox, array $recipients): bool
    {
        foreach ($recipients as $recipient) {
            if ($this->isOurAddress($recipient['email'], $mailbox)) {
                return true;
            }
        }

        return false;
    }

    private function isOurAddress(string $email, string $mailbox): bool
    {
        $email = strtolower(trim($email));
        $mailbox = strtolower(trim($mailbox));

        if ($email === '' || $mailbox === '') {
            return false;
        }

        if ($email === $mailbox) {
            return true;
        }

        $emailDomain = $this->emailDomain($email);
        $mailboxDomain = $this->emailDomain($mailbox);

        if ($emailDomain !== '' && $mailboxDomain !== '' && $emailDomain === $mailboxDomain) {
            return true;
        }

        return $emailDomain !== '' && in_array($emailDomain, $this->companyDomains(), true);
    }

    /**
     * @return list<string>
     */
    private function companyDomains(): array
    {
        $domains = config('inbound_email.recipient_resolver.company_domains');

        if (! is_array($domains) || $domains === []) {
            return ['radiumbox.com', 'rdservice.in', 'rdservice.net'];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $domain): string => strtolower(trim((string) $domain)),
            $domains,
        )));
    }

    private function emailDomain(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false) {
            return '';
        }

        return strtolower(substr($email, $at + 1));
    }

    private function roleLabel(string $role): ?string
    {
        return match ($role) {
            self::ROLE_TO => 'Direct (To)',
            self::ROLE_CC => 'In CC',
            self::ROLE_BCC => 'In BCC',
            default => null,
        };
    }

    private function roleTitle(string $role, ?string $mailbox): ?string
    {
        $mailbox = strtolower(trim((string) $mailbox));
        $mailboxLabel = $mailbox !== '' ? $mailbox : 'our mailbox';

        return match ($role) {
            self::ROLE_TO => $mailboxLabel.' was addressed in To.',
            self::ROLE_CC => $mailboxLabel.' was included in CC, not To.',
            self::ROLE_BCC => $mailboxLabel.' was not listed in To or CC, so this mailbox was likely BCC’d.',
            default => null,
        };
    }

    /**
     * @param  list<array{name: ?string, email: string, display: string}>  $recipients
     */
    private function displayList(array $recipients): string
    {
        return implode(', ', array_column($recipients, 'display'));
    }
}
