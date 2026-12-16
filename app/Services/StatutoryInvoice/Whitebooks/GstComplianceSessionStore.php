<?php

namespace App\Services\StatutoryInvoice\Whitebooks;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Encrypted GSTN session token and pending OTP transaction id, keyed by GSTIN.
 * The OTP itself is never stored.
 */
final class GstComplianceSessionStore
{
    public const SESSION_PREFIX = 'statutory:gst-compliance:session:v1:';

    public const PENDING_TXN_PREFIX = 'statutory:gst-compliance:otp-txn:v1:';

    public function rememberPendingTxn(string $gstin, string $txn): void
    {
        Cache::put(
            self::PENDING_TXN_PREFIX.$gstin,
            Crypt::encryptString($txn),
            now()->addMinutes(10),
        );
    }

    public function pendingTxn(string $gstin): ?string
    {
        $cached = Cache::get(self::PENDING_TXN_PREFIX.$gstin);
        if (! is_string($cached) || $cached === '') {
            return null;
        }

        try {
            $txn = Crypt::decryptString($cached);
        } catch (Throwable) {
            $this->forgetPendingTxn($gstin);

            return null;
        }

        $txn = trim($txn);

        return $txn === '' ? null : $txn;
    }

    public function forgetPendingTxn(string $gstin): void
    {
        Cache::forget(self::PENDING_TXN_PREFIX.$gstin);
    }

    public function store(string $gstin, string $token, string $txn, int $ttlMinutes): void
    {
        $payload = json_encode([
            'token' => $token,
            'txn' => $txn,
        ], JSON_THROW_ON_ERROR);

        Cache::put(
            self::SESSION_PREFIX.$gstin,
            Crypt::encryptString($payload),
            now()->addMinutes($ttlMinutes),
        );
    }

    public function connected(string $gstin): bool
    {
        return $this->session($gstin) !== null;
    }

    /**
     * @return array{token: string, txn: string}|null
     */
    public function session(string $gstin): ?array
    {
        $cached = Cache::get(self::SESSION_PREFIX.$gstin);
        if (! is_string($cached) || $cached === '') {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($cached), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->forget($gstin);

            return null;
        }

        if (! is_array($decoded)) {
            $this->forget($gstin);

            return null;
        }

        $token = $decoded['token'] ?? null;
        $txn = $decoded['txn'] ?? null;
        if (! is_string($token) || trim($token) === '' || ! is_string($txn) || trim($txn) === '') {
            $this->forget($gstin);

            return null;
        }

        return [
            'token' => trim($token),
            'txn' => trim($txn),
        ];
    }

    public function forget(string $gstin): void
    {
        Cache::forget(self::SESSION_PREFIX.$gstin);
    }
}
