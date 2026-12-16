<?php

namespace App\Services\StatutoryInvoice\Whitebooks;

use App\Services\StatutoryInvoice\BuyerGstin;
use App\Services\StatutoryInvoice\Whitebooks\Data\GstComplianceLocation;
use App\Services\StatutoryInvoice\Whitebooks\Data\GstComplianceResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only WhiteBooks GST API session for notices, ledger balances, and GSTR-2B.
 * Uses the statutory e-invoice GSP credentials and per-location GST username.
 * Does not call e-way bill, IMS write, or GST return filing endpoints.
 */
final class WhitebooksGstComplianceClient
{
    public const OTP_PATH = '/authentication/otprequest';

    public const TOKEN_PATH = '/authentication/authtoken';

    public const NOTICE_LIST_PATH = '/notices/noticelist';

    public const NOTICE_DETAILS_PATH = '/notices/noticedetails';

    public const BALANCE_PATH = '/ledgers/bal';

    public const LIABILITY_PATH = '/ledgers/taxpayable';

    public const BLOCKED_PATH = '/ledgers/itcblocktrandetls';

    public const GSTR2B_PATH = '/gstr2b/all';

    public function __construct(
        private readonly WhitebooksGstComplianceResponseMapper $mapper,
        private readonly GstComplianceSessionStore $sessions,
    ) {}

    public static function isReturnPeriod(string $period): bool
    {
        return preg_match('/^(0[1-9]|1[0-2])20\d{2}$/', $period) === 1;
    }

    public function isReady(string $locationKey): bool
    {
        return $this->enabled() && $this->location($locationKey) !== null && $this->transportReady() === null;
    }

    public function isConnected(string $locationKey): bool
    {
        $location = $this->location($locationKey);

        return $location !== null && $this->sessions->connected($location->gstin);
    }

    public function requestOtp(string $locationKey): GstComplianceResult
    {
        $ready = $this->prepare($locationKey);
        if ($ready instanceof GstComplianceResult) {
            return $ready;
        }

        $response = $this->send(self::OTP_PATH, [
            'email' => $this->email(),
        ], $this->authHeaders($ready), false, $ready->gstin);

        if ($response instanceof GstComplianceResult) {
            return $response;
        }

        $rejected = $this->interpret($response, false, $ready->gstin, 'rejected', 'WhiteBooks could not send the OTP.');
        if ($rejected !== null) {
            return $rejected;
        }

        $txn = $this->mapper->txn($response);
        if ($txn === null) {
            return $this->malformed();
        }

        $this->sessions->rememberPendingTxn($ready->gstin, $txn);

        return GstComplianceResult::success('OTP sent to the GST registered mobile and email.', [
            'otp_sent' => true,
            'location' => $ready->key,
        ]);
    }

    public function verifyOtp(string $locationKey, string $otp): GstComplianceResult
    {
        $otp = trim($otp);
        if (preg_match('/^\d{6}$/', $otp) !== 1) {
            return GstComplianceResult::failure('invalid_otp', 'Enter the 6-digit OTP.');
        }

        $ready = $this->prepare($locationKey);
        if ($ready instanceof GstComplianceResult) {
            return $ready;
        }

        $txn = $this->sessions->pendingTxn($ready->gstin);
        if ($txn === null) {
            return GstComplianceResult::failure('otp_required', 'Request an OTP before verifying.');
        }

        $response = $this->send(self::TOKEN_PATH, [
            'email' => $this->email(),
            'otp' => $otp,
        ], $this->authHeaders($ready, $txn), false, $ready->gstin);

        if ($response instanceof GstComplianceResult) {
            return $response;
        }

        $rejected = $this->interpret($response, false, $ready->gstin, 'invalid_otp', 'The OTP was not accepted. Request a new one if it expired.');
        if ($rejected !== null) {
            return $rejected;
        }

        $token = $this->mapper->authToken($response);
        if ($token === null) {
            return $this->malformed();
        }

        $liveTxn = $this->mapper->txn($response) ?? $txn;
        $this->sessions->store($ready->gstin, $token, $liveTxn, $this->mapper->expiryMinutes($response));
        $this->sessions->forgetPendingTxn($ready->gstin);

        return GstComplianceResult::success('GSTN session connected.', [
            'connected' => true,
            'location' => $ready->key,
        ]);
    }

    public function listNotices(string $locationKey, ?string $date = null): GstComplianceResult
    {
        $noticeDate = $this->noticeDate($date);
        if ($noticeDate instanceof GstComplianceResult) {
            return $noticeDate;
        }

        $call = $this->authorizedGet($locationKey, self::NOTICE_LIST_PATH, function (GstComplianceLocation $location) use ($noticeDate): array {
            return [
                'gstin' => $location->gstin,
                'date' => $noticeDate,
                'email' => $this->email(),
            ];
        });

        if ($call instanceof GstComplianceResult) {
            return $call;
        }

        return GstComplianceResult::success('Notices loaded.', [
            'date' => $noticeDate,
            'notices' => $this->mapper->notices($call),
        ]);
    }

    public function getNoticeDetails(string $locationKey, string $refId): GstComplianceResult
    {
        $refId = trim($refId);
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $refId) !== 1) {
            return GstComplianceResult::failure('invalid_ref', 'Notice reference is not valid.');
        }

        $call = $this->authorizedGet($locationKey, self::NOTICE_DETAILS_PATH, function (GstComplianceLocation $location) use ($refId): array {
            return [
                'gstin' => $location->gstin,
                'refId' => $refId,
                'email' => $this->email(),
            ];
        });

        if ($call instanceof GstComplianceResult) {
            return $call;
        }

        return GstComplianceResult::success('Notice details loaded.', $this->mapper->noticeDetails($call, $refId));
    }

    public function getLedgerBalances(string $locationKey, ?string $period = null): GstComplianceResult
    {
        $returnPeriod = $this->returnPeriod($period);
        if ($returnPeriod instanceof GstComplianceResult) {
            return $returnPeriod;
        }

        $balance = $this->authorizedGet($locationKey, self::BALANCE_PATH, function (GstComplianceLocation $location) use ($returnPeriod): array {
            return [
                'gstin' => $location->gstin,
                'retperiod' => $returnPeriod,
                'email' => $this->email(),
            ];
        });
        if ($balance instanceof GstComplianceResult) {
            return $balance;
        }

        $liability = $this->authorizedGet($locationKey, self::LIABILITY_PATH, function (GstComplianceLocation $location) use ($returnPeriod): array {
            return [
                'gstin' => $location->gstin,
                'retperiod' => $returnPeriod,
                'rettype' => 'GSTR3B',
                'email' => $this->email(),
            ];
        });
        if ($liability instanceof GstComplianceResult && $liability->code !== 'not_found') {
            return $liability;
        }

        [$from, $to] = $this->periodDateRange($returnPeriod);
        $blocked = $this->authorizedGet($locationKey, self::BLOCKED_PATH, function (GstComplianceLocation $location) use ($from, $to): array {
            return [
                'gstin' => $location->gstin,
                'frdt' => $from,
                'todt' => $to,
                'email' => $this->email(),
            ];
        });
        if ($blocked instanceof GstComplianceResult && $blocked->code !== 'not_found') {
            return $blocked;
        }

        return GstComplianceResult::success('Ledger balances loaded.', $this->mapper->balances(
            $balance,
            $liability instanceof GstComplianceResult ? null : $liability,
            $blocked instanceof GstComplianceResult ? null : $blocked,
            $returnPeriod,
        ));
    }

    public function getGstr2b(string $locationKey, string $returnPeriod): GstComplianceResult
    {
        $returnPeriod = strtoupper(trim($returnPeriod));
        if (! self::isReturnPeriod($returnPeriod)) {
            return GstComplianceResult::failure('invalid_period', 'Return period must look like 122026.');
        }

        $call = $this->authorizedGet($locationKey, self::GSTR2B_PATH, function (GstComplianceLocation $location) use ($returnPeriod): array {
            return [
                'gstin' => $location->gstin,
                'rtnprd' => $returnPeriod,
                'email' => $this->email(),
            ];
        });

        if ($call instanceof GstComplianceResult) {
            return $call;
        }

        return GstComplianceResult::success('GSTR-2B loaded.', $this->mapper->gstr2b($call, $returnPeriod));
    }

    private function prepare(string $locationKey): GstComplianceLocation|GstComplianceResult
    {
        if (! $this->enabled()) {
            return GstComplianceResult::failure('unconfigured', 'GST compliance is turned off.');
        }

        $transport = $this->transportReady();
        if ($transport !== null) {
            return $transport;
        }

        $location = $this->location($locationKey);
        if ($location === null) {
            if (! in_array(strtolower(trim($locationKey)), ['mumbai', 'delhi'], true)) {
                return GstComplianceResult::failure('invalid_location', 'Choose Mumbai or Delhi.');
            }

            return GstComplianceResult::failure('unconfigured', 'This GST location is not configured.');
        }

        return $location;
    }

    /**
     * @param  callable(GstComplianceLocation): array<string, string>  $query
     * @return array<string, mixed>|GstComplianceResult
     */
    private function authorizedGet(string $locationKey, string $path, callable $query): array|GstComplianceResult
    {
        $ready = $this->prepare($locationKey);
        if ($ready instanceof GstComplianceResult) {
            return $ready;
        }

        $session = $this->sessions->session($ready->gstin);
        if ($session === null) {
            return GstComplianceResult::failure('session_expired', 'GSTN session expired. Send a new OTP.');
        }

        $response = $this->send($path, $query($ready), $this->sessionHeaders($ready, $session), true, $ready->gstin);
        if ($response instanceof GstComplianceResult) {
            return $response;
        }

        $rejected = $this->interpret($response, true, $ready->gstin, 'rejected', 'WhiteBooks could not complete this request.');
        if ($rejected !== null) {
            return $rejected;
        }

        return $response;
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers
     * @return array<string, mixed>|GstComplianceResult
     */
    private function send(string $path, array $query, array $headers, bool $sessionScoped, string $gstin): array|GstComplianceResult
    {
        $correlationId = (string) Str::uuid();

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->acceptJson()
                ->timeout($this->timeoutSeconds())
                ->withHeaders($headers)
                ->withUserAgent('RadiumDesk/gst-compliance')
                ->get($path, $query);

            $status = $response->status();
            if ($status === 429) {
                return GstComplianceResult::failure('rate_limited', 'WhiteBooks rate limit reached. Try again in a few minutes.');
            }

            if ($status === 401) {
                if ($sessionScoped) {
                    $this->sessions->forget($gstin);

                    return GstComplianceResult::failure('session_expired', 'GSTN session expired. Send a new OTP.');
                }

                return GstComplianceResult::failure('unauthorized', 'WhiteBooks rejected the GST login.');
            }

            if ($status === 404) {
                return GstComplianceResult::failure('not_found', 'WhiteBooks returned no record.');
            }

            if ($status === 408 || $status >= 500) {
                return GstComplianceResult::failure('unavailable', 'WhiteBooks is unavailable right now. Try again later.');
            }

            if ($status < 200 || $status >= 300) {
                return GstComplianceResult::failure('unavailable', 'WhiteBooks could not complete this request.');
            }

            $body = $response->json();
            if (! is_array($body)) {
                return $this->malformed();
            }

            return $body;
        } catch (ConnectionException $exception) {
            Log::notice('gst_compliance.timeout', [
                'path' => $path,
                'correlation_id' => $correlationId,
                'exception' => $exception::class,
            ]);

            return GstComplianceResult::failure('timeout', 'WhiteBooks did not respond in time. Try again.');
        } catch (Throwable $exception) {
            Log::warning('gst_compliance.error', [
                'path' => $path,
                'correlation_id' => $correlationId,
                'exception' => $exception::class,
            ]);

            return GstComplianceResult::failure('unavailable', 'WhiteBooks could not complete this request.');
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function interpret(array $body, bool $sessionScoped, string $gstin, string $code, string $message): ?GstComplianceResult
    {
        if ($this->accepted($body)) {
            return null;
        }

        if ($sessionScoped && $this->looksLikeSessionFailure($body)) {
            $this->sessions->forget($gstin);

            return GstComplianceResult::failure('session_expired', 'GSTN session expired. Send a new OTP.');
        }

        return GstComplianceResult::failure($code, $message);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function accepted(array $body): bool
    {
        $layers = [$body];
        if (is_array($body['data'] ?? null)) {
            $layers[] = $body['data'];
        }

        foreach ($layers as $layer) {
            if (! array_key_exists('status_cd', $layer) && ! array_key_exists('status', $layer)) {
                continue;
            }

            $status = strtolower(trim((string) ($layer['status_cd'] ?? $layer['status'])));
            if (! in_array($status, ['1', 'success', 'ok'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function looksLikeSessionFailure(array $body): bool
    {
        $error = $body['error'] ?? $body['error_msg'] ?? $body['status_desc'] ?? '';
        if (is_array($error)) {
            $error = json_encode($error) ?: '';
        }

        $code = '';
        if (is_array($body['error'] ?? null)) {
            $code = (string) ($body['error']['error_cd'] ?? $body['error']['errorCode'] ?? '');
        }
        $code .= ' '.(string) ($body['error_cd'] ?? '');

        $text = strtolower(trim((string) $error.' '.$code));

        return str_contains($text, 'auth token')
            || str_contains($text, 'authtoken')
            || str_contains($text, 'invalid token')
            || str_contains($text, 'token expired')
            || str_contains($text, 'auth403');
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(GstComplianceLocation $location, ?string $txn = null): array
    {
        $headers = [
            'gst_username' => $location->username,
            'state_cd' => $location->stateCode,
            'ip_address' => $this->ipAddress(),
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
        ];

        if ($txn !== null) {
            $headers['txn'] = $txn;
        }

        return $headers;
    }

    /**
     * @param  array{token: string, txn: string}  $session
     * @return array<string, string>
     */
    private function sessionHeaders(GstComplianceLocation $location, array $session): array
    {
        return $this->authHeaders($location, $session['txn']) + [
            'auth-token' => $session['token'],
        ];
    }

    private function location(string $locationKey): ?GstComplianceLocation
    {
        $key = strtolower(trim($locationKey));
        if (! in_array($key, ['mumbai', 'delhi'], true)) {
            return null;
        }

        $configured = config('statutory_invoices.location_series.locations.'.$key, []);
        $issuer = config('statutory_invoices.einvoice.issuers.'.$key, []);
        if (! is_array($configured) || ! is_array($issuer)) {
            return null;
        }

        $gstin = BuyerGstin::normalize(is_string($configured['gstin'] ?? null) ? $configured['gstin'] : null);
        $stateCode = is_string($configured['gst_state_code'] ?? null) ? trim($configured['gst_state_code']) : '';
        $username = is_string($issuer['gst_username'] ?? null) ? trim($issuer['gst_username']) : '';

        if ($gstin === null || ! BuyerGstin::isValid($gstin) || $stateCode === '' || ! str_starts_with($gstin, $stateCode) || $username === '') {
            return null;
        }

        return new GstComplianceLocation(
            key: $key,
            label: $key === 'mumbai' ? 'Mumbai (27)' : 'Delhi (07)',
            gstin: $gstin,
            stateCode: $stateCode,
            username: $username,
        );
    }

    private function noticeDate(?string $date): string|GstComplianceResult
    {
        if ($date === null || trim($date) === '') {
            return now('Asia/Kolkata')->format('d/m/Y');
        }

        $date = trim($date);
        if (preg_match('/^(0[1-9]|[12]\d|3[01])\/(0[1-9]|1[0-2])\/20\d{2}$/', $date) !== 1) {
            return GstComplianceResult::failure('invalid_date', 'Date must look like 16/12/2026.');
        }

        return $date;
    }

    private function returnPeriod(?string $period): string|GstComplianceResult
    {
        if ($period === null || trim($period) === '') {
            return now('Asia/Kolkata')->format('mY');
        }

        $period = trim($period);
        if (! self::isReturnPeriod($period)) {
            return GstComplianceResult::failure('invalid_period', 'Return period must look like 122026.');
        }

        return $period;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function periodDateRange(string $period): array
    {
        $start = Carbon::createFromFormat('!mY', $period, 'Asia/Kolkata');
        if ($start === false) {
            $start = now('Asia/Kolkata')->startOfMonth();
        }

        return [$start->format('d-m-Y'), $start->copy()->endOfMonth()->format('d-m-Y')];
    }

    private function transportReady(): ?GstComplianceResult
    {
        if ($this->baseUrl() === '' || ! str_starts_with($this->baseUrl(), 'https://')) {
            return GstComplianceResult::failure('unconfigured', 'GST compliance is not configured.');
        }

        if ($this->clientId() === '' || $this->clientSecret() === '' || $this->email() === '' || $this->ipAddress() === '') {
            return GstComplianceResult::failure('unconfigured', 'GST compliance is not configured.');
        }

        return null;
    }

    private function malformed(): GstComplianceResult
    {
        return GstComplianceResult::failure('malformed', 'WhiteBooks returned a response Desk could not read.');
    }

    private function enabled(): bool
    {
        return (bool) config('statutory_invoices.gst_compliance_cockpit.enabled', false);
    }

    private function baseUrl(): string
    {
        $base = config('statutory_invoices.einvoice.gsp_base_url');

        return is_string($base) ? rtrim(trim($base), '/') : '';
    }

    private function clientId(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_client_id');

        return is_string($value) ? trim($value) : '';
    }

    private function clientSecret(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_client_secret');

        return is_string($value) ? trim($value) : '';
    }

    private function email(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_email');

        return is_string($value) ? trim($value) : '';
    }

    private function ipAddress(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_ip_address');
        if (! is_string($value)) {
            return '';
        }

        $value = trim($value);

        return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $value : '';
    }

    private function timeoutSeconds(): int
    {
        return max(1, (int) config('statutory_invoices.einvoice.timeout_seconds', 30));
    }
}
