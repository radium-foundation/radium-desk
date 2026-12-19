<?php

namespace App\Services\IncomingEmail;

use Illuminate\Support\Carbon;

class InboundEmailReceivedAtResolver
{
    public const FUTURE_SKEW_HOURS = 24;

    public const PAST_SKEW_DAYS = 7;

    /**
     * Resolve inbound receipt time for a Gmail API message payload.
     *
     * Priority 1: Gmail internalDate (milliseconds since epoch).
     * Priority 2: RFC Date header (clamped during live sync).
     * Priority 3: reference time (typically sync "now").
     *
     * @param  array<string, mixed>  $gmailMessage  Full or partial Gmail users.messages resource
     * @param  array<string, string>  $headers  Lowercase header map (e.g. from GmailMessageMapper)
     */
    public function resolveFromGmailMessage(
        array $gmailMessage,
        array $headers,
        ?Carbon $reference = null,
        bool $historicalBackfill = false,
    ): Carbon {
        $reference ??= now();
        $timezone = (string) config('app.timezone');

        $internalDateMs = $this->extractInternalDateMilliseconds($gmailMessage);
        if ($internalDateMs !== null) {
            return Carbon::createFromTimestampMs($internalDateMs, $timezone);
        }

        $headerDate = $this->parseRfcDateHeader($headers['date'] ?? null, $timezone);
        if ($headerDate instanceof Carbon) {
            if ($historicalBackfill || $this->headerDateWithinLiveSyncSkew($headerDate, $reference)) {
                return $headerDate;
            }
        }

        return $reference->copy();
    }

    /**
     * @param  array<string, mixed>  $gmailMessage
     */
    public function extractInternalDateMilliseconds(array $gmailMessage): ?int
    {
        $raw = $gmailMessage['internalDate'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            return $this->normalizeEpochMilliseconds($raw);
        }

        if (is_float($raw)) {
            return $this->normalizeEpochMilliseconds((int) round($raw));
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return null;
            }

            return $this->normalizeEpochMilliseconds((int) $trimmed);
        }

        if (is_numeric($raw)) {
            return $this->normalizeEpochMilliseconds((int) $raw);
        }

        return null;
    }

    private function normalizeEpochMilliseconds(int $value): ?int
    {
        if ($value <= 0) {
            return null;
        }

        // Gmail returns ms; tolerate second-granularity values from fixtures or bad payloads.
        if ($value < 1_000_000_000_000) {
            return $value * 1000;
        }

        return $value;
    }

    private function parseRfcDateHeader(mixed $value, string $timezone): ?Carbon
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        // RFC 5322 weekday is often wrong on mobile clients; parse the datetime without it.
        $withoutWeekday = preg_replace('/^[A-Za-z]{3},\s*/', '', $value);
        $candidate = is_string($withoutWeekday) && $withoutWeekday !== '' ? $withoutWeekday : $value;

        try {
            return Carbon::parse($candidate)->timezone($timezone);
        } catch (\Throwable) {
            return null;
        }
    }

    private function headerDateWithinLiveSyncSkew(Carbon $headerDate, Carbon $reference): bool
    {
        if ($headerDate->greaterThan($reference->copy()->addHours(self::FUTURE_SKEW_HOURS))) {
            return false;
        }

        if ($headerDate->lessThan($reference->copy()->subDays(self::PAST_SKEW_DAYS))) {
            return false;
        }

        return true;
    }
}
