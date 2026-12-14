<?php

namespace App\Services\Oem\Startek;

use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Oem\Startek\Data\StartekActivationResultData;
use App\Services\Oem\Startek\Data\StartekDeviceInfoData;
use App\Services\Oem\Startek\Data\StartekRenewalQuoteData;
use App\Services\Oem\Startek\Data\StartekRenewalResultData;
use App\Services\Oem\Startek\Data\StartekWalletSummaryData;
use App\Services\Oem\Startek\Exceptions\StartekAcplActivationInProgressException;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
use App\Services\Oem\Startek\Exceptions\StartekAcplRenewalInProgressException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StartekAcplAdapterService
{
    private const DEVICE_INFO_PATH = '/AcplPurchase/OemDeviceInformation.aspx';

    private const SUBSCRIPTION_PATH = '/AcplPurchase/OemSubscriptionExtension.aspx';

    private const ACTIVATION_PATH = '/AcplPurchase/OemDeviceActivation.aspx';

    public const WALLET_CACHE_KEY = 'startek.acpl.wallet.summary';

    private const RENEWAL_PREVIEW_CACHE_PREFIX = 'startek.acpl.renew.preview.';

    private const RENEWAL_PREVIEW_TTL_SECONDS = 300;

    private const RENEWAL_LOCK_SECONDS = 90;

    private const RENEWAL_PRICE_DRIFT_TOLERANCE = 0.01;

    public function __construct(
        private readonly StartekAdapterConfiguration $configuration,
        private readonly StartekAcplWebFormsTransport $transport,
        private readonly StartekViewStateFormBuilder $formBuilder,
        private readonly StartekDeviceInformationParser $deviceParser,
        private readonly StartekSubscriptionExtensionParser $subscriptionParser,
        private readonly StartekDeviceActivationParser $activationParser,
    ) {}

    public function lookupDevice(string $serial): StartekDeviceInfoData
    {
        $this->assertLiveAllowed();
        $normalized = $this->normalizeSerial($serial);

        $page = $this->transport->getPage(self::DEVICE_INFO_PATH);
        $fields = $this->formBuilder->buildFreshSubmission($page, [
            'txtSingleSrno' => $normalized,
            'btnSearch' => 'Search',
        ]);

        $html = $this->transport->postForm(self::DEVICE_INFO_PATH, $fields);

        return $this->deviceParser->parseSingleSearchHtml($html, $normalized);
    }

    /**
     * @param  list<string>  $serials
     * @return list<StartekDeviceInfoData>
     */
    public function lookupDevicesBulk(array $serials): array
    {
        $this->assertLiveAllowed();
        $normalized = array_values(array_filter(array_map(
            fn (string $serial): ?string => $this->normalizeSerial($serial),
            $serials,
        )));

        if ($normalized === []) {
            return [];
        }

        $page = $this->transport->getPage(self::DEVICE_INFO_PATH);
        $fields = $this->formBuilder->buildFreshSubmission($page, [
            'txtMultiSrno' => implode("\n", $normalized),
            'btnExport' => 'Export to Excel',
        ]);

        $csv = $this->transport->postForm(self::DEVICE_INFO_PATH, $fields);

        return $this->deviceParser->parseCsv($csv);
    }

    public function getWalletSummary(bool $forceRefresh = false): StartekWalletSummaryData
    {
        $this->assertLiveAllowed();

        if ($forceRefresh) {
            Cache::forget(self::WALLET_CACHE_KEY);
        }

        $cached = Cache::get(self::WALLET_CACHE_KEY);
        if (is_array($cached)) {
            return $this->walletFromCachePayload($cached, fromCache: true);
        }

        $html = $this->transport->getPage(self::SUBSCRIPTION_PATH);
        $summary = $this->subscriptionParser->parseWalletPage($html, fromCache: false);
        Cache::put(
            self::WALLET_CACHE_KEY,
            $summary->toArray(),
            now()->addMinutes($this->configuration->walletCacheMinutes()),
        );

        $this->maybeDispatchWalletLowBalanceAlert($summary->availableCredit);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function walletFromCachePayload(array $payload, bool $fromCache): StartekWalletSummaryData
    {
        return new StartekWalletSummaryData(
            availableCredit: (float) ($payload['available_credit'] ?? 0),
            listPrices: (array) ($payload['list_prices'] ?? []),
            discountedPrices: (array) ($payload['discounted_prices'] ?? []),
            selfDiscountPercent: isset($payload['self_discount_percent']) ? (string) $payload['self_discount_percent'] : null,
            otherDiscountPercent: isset($payload['other_discount_percent']) ? (string) $payload['other_discount_percent'] : null,
            fromCache: $fromCache,
        );
    }

    /**
     * @param  list<string>  $serials
     */
    public function previewRenewalQuote(array $serials, string $plan = '1Y'): StartekRenewalQuoteData
    {
        $this->assertLiveAllowed();
        $plan = $this->normalizePlan($plan);
        $normalized = array_values(array_filter(array_map(
            fn (string $serial): ?string => $this->normalizeSerial($serial),
            $serials,
        )));

        if ($normalized === []) {
            throw new InvalidArgumentException('At least one serial number is required.');
        }

        $page = $this->transport->getPage(self::SUBSCRIPTION_PATH);
        $filterFields = $this->formBuilder->buildFreshSubmission($page, [
            'txtSrnoList' => implode("\n", $normalized),
            'btnFilter' => 'Check serial numbers',
        ]);
        $stepTwoHtml = $this->transport->postForm(self::SUBSCRIPTION_PATH, $filterFields);

        $summaryFields = $this->formBuilder->buildFreshSubmission($stepTwoHtml, [
            'subscription' => $plan,
            'btnNextSummary' => 'Continue to summary',
        ]);

        $summaryHtml = $this->transport->postForm(self::SUBSCRIPTION_PATH, $summaryFields);

        return $this->subscriptionParser->parseQuoteSummary($summaryHtml, $normalized, $plan);
    }

    /**
     * One serial per call. Dry-run never posts btnConfirm. Live renewal requires the env flag,
     * a single-use preview token, and an atomic per-serial lock.
     *
     * @param  array<string, mixed>  $options
     */
    public function renewSubscription(string $serial, string $plan = '1Y', array $options = [], bool $dryRun = true): StartekRenewalResultData
    {
        $this->assertLiveAllowed();
        $normalized = $this->normalizeSerial($serial);
        if ($normalized === null) {
            throw new InvalidArgumentException('Serial number is required.');
        }

        $plan = $this->normalizePlan($plan);
        $orderReference = trim((string) ($options['order_reference'] ?? ''));
        $userId = (int) ($options['user_id'] ?? 0);

        $device = $this->lookupDevice($normalized);
        $quote = $this->previewRenewalQuote([$normalized], $plan);
        $wallet = $this->getWalletSummary(forceRefresh: true);
        $devicePayload = $this->devicePayload($device);
        $blockReason = $this->renewalBlockReason($device, $quote, $wallet);
        $totalPayable = round($quote->totalPayable, 2);
        $walletBefore = round($wallet->availableCredit, 2);
        $projectedWalletAfter = round($walletBefore - $totalPayable, 2);

        if ($dryRun) {
            if ($blockReason !== null) {
                return $this->makeRenewalResult(
                    serial: $normalized,
                    plan: $plan,
                    status: StartekRenewalResultData::STATUS_INELIGIBLE,
                    message: $blockReason,
                    dryRun: true,
                    renewalAllowed: false,
                    previousValidityDate: $device->validityDate,
                    totalPayable: $totalPayable,
                    walletBefore: $walletBefore,
                    quote: $quote->toArray(),
                    device: $devicePayload,
                );
            }

            if ($userId <= 0) {
                throw new InvalidArgumentException('Authenticated user is required to preview a renewal.');
            }

            $previewToken = $this->issueRenewalPreviewToken(
                $normalized,
                $plan,
                $totalPayable,
                $orderReference,
                $userId,
            );

            return $this->makeRenewalResult(
                serial: $normalized,
                plan: $plan,
                status: StartekRenewalResultData::STATUS_PREVIEW,
                message: 'Dry-run preview only — no ACPL renewal confirm will be sent.',
                dryRun: true,
                renewalAllowed: true,
                previousValidityDate: $device->validityDate,
                totalPayable: $totalPayable,
                walletBefore: $walletBefore,
                walletAfter: $projectedWalletAfter,
                previewToken: $previewToken,
                quote: $quote->toArray(),
                device: $devicePayload,
            );
        }

        if (! $this->configuration->isRenewalEnabled()) {
            throw new StartekAcplDisabledException('Startek ACPL RD service renewal is disabled.');
        }

        if ($blockReason !== null) {
            return $this->makeRenewalResult(
                serial: $normalized,
                plan: $plan,
                status: StartekRenewalResultData::STATUS_INELIGIBLE,
                message: $blockReason,
                dryRun: false,
                renewalAllowed: false,
                previousValidityDate: $device->validityDate,
                totalPayable: $totalPayable,
                walletBefore: $walletBefore,
                quote: $quote->toArray(),
                device: $devicePayload,
            );
        }

        $previewToken = trim((string) ($options['preview_token'] ?? ''));
        if ($previewToken === '') {
            throw new InvalidArgumentException('Preview token is required.');
        }

        $previewPayload = $this->readRenewalPreviewToken($previewToken, $normalized, $plan, $userId, $orderReference);
        $previewedTotal = round((float) ($previewPayload['total_payable'] ?? 0), 2);

        $lock = Cache::lock('startek.acpl.renew.'.$normalized, self::RENEWAL_LOCK_SECONDS);
        if (! $lock->get()) {
            throw new StartekAcplRenewalInProgressException(
                'A renewal request for this serial is already in progress. Please wait and try again.',
            );
        }

        try {
            $this->readRenewalPreviewToken($previewToken, $normalized, $plan, $userId, $orderReference);
            $this->consumeRenewalPreviewToken($previewToken);

            $page = $this->transport->getPage(self::SUBSCRIPTION_PATH);
            $filterFields = $this->formBuilder->buildFreshSubmission($page, [
                'txtSrnoList' => $normalized,
                'btnFilter' => 'Check serial numbers',
            ]);
            $stepTwoHtml = $this->transport->postForm(self::SUBSCRIPTION_PATH, $filterFields);
            $summaryFields = $this->formBuilder->buildFreshSubmission($stepTwoHtml, [
                'subscription' => $plan,
                'btnNextSummary' => 'Continue to summary',
            ]);
            $summaryHtml = $this->transport->postForm(self::SUBSCRIPTION_PATH, $summaryFields);
            $freshQuote = $this->subscriptionParser->parseQuoteSummary($summaryHtml, [$normalized], $plan);
            $freshTotal = round($freshQuote->totalPayable, 2);

            if ($freshTotal > $previewedTotal + self::RENEWAL_PRICE_DRIFT_TOLERANCE) {
                return $this->makeRenewalResult(
                    serial: $normalized,
                    plan: $plan,
                    status: StartekRenewalResultData::STATUS_FAILED,
                    message: sprintf(
                        'ACPL renewal total increased from %.2f to %.2f. Confirm was not submitted. Run preview again.',
                        $previewedTotal,
                        $freshTotal,
                    ),
                    dryRun: false,
                    renewalAllowed: false,
                    previousValidityDate: $device->validityDate,
                    totalPayable: $freshTotal,
                    walletBefore: $walletBefore,
                    walletAfter: $walletBefore,
                    quote: $freshQuote->toArray(),
                    device: $devicePayload,
                );
            }

            $confirmButton = $this->subscriptionParser->extractConfirmButton($summaryHtml);
            if ($confirmButton === null) {
                return $this->makeRenewalResult(
                    serial: $normalized,
                    plan: $plan,
                    status: StartekRenewalResultData::STATUS_FAILED,
                    message: 'ACPL summary did not include a confirm button. Renewal was not submitted.',
                    dryRun: false,
                    renewalAllowed: false,
                    previousValidityDate: $device->validityDate,
                    totalPayable: $freshTotal,
                    walletBefore: $walletBefore,
                    walletAfter: $walletBefore,
                    quote: $freshQuote->toArray(),
                    device: $devicePayload,
                );
            }

            $confirmFields = $this->formBuilder->buildFreshSubmission($summaryHtml, [
                $confirmButton['name'] => $confirmButton['value'],
            ]);
            $resultHtml = $this->transport->postForm(self::SUBSCRIPTION_PATH, $confirmFields);
            $parsed = $this->subscriptionParser->parseRenewalResponse($resultHtml, $normalized, $plan);
            Cache::forget(self::WALLET_CACHE_KEY);

            $newValidity = $parsed['new_validity_date'] ?? null;
            try {
                $refreshed = $this->lookupDevice($normalized);
                if ($refreshed->validityDate !== null) {
                    $newValidity = $refreshed->validityDate;
                }
            } catch (\Throwable) {
                // Best-effort readback of the new validity date.
            }

            $status = (string) ($parsed['status'] ?? StartekRenewalResultData::STATUS_UNCERTAIN);
            $message = (string) ($parsed['message'] ?? 'ACPL renewal returned an uncertain response.');
            $oemReference = is_string($parsed['oem_reference'] ?? null) && $parsed['oem_reference'] !== ''
                ? $parsed['oem_reference']
                : null;
            $confirmed = $status === StartekRenewalResultData::STATUS_RENEWED
                || $this->validityDateExtended($newValidity, $device->validityDate)
                || ($oemReference !== null && $this->renewalMessageIsSuccess($message));

            if ($confirmed && $status !== StartekRenewalResultData::STATUS_RENEWED) {
                $status = StartekRenewalResultData::STATUS_RENEWED;
                if (! $this->renewalMessageIsSuccess($message)) {
                    $message = sprintf('RD service validity extended successfully for %s (%s).', $normalized, $plan);
                }
            }

            $renewed = $status === StartekRenewalResultData::STATUS_RENEWED;
            $chargedTotal = $renewed ? $freshTotal : $totalPayable;

            return $this->makeRenewalResult(
                serial: $normalized,
                plan: $plan,
                status: $status,
                message: $message,
                dryRun: false,
                renewalAllowed: false,
                oemReference: $oemReference,
                previousValidityDate: $device->validityDate,
                newValidityDate: $newValidity,
                totalPayable: $chargedTotal,
                walletBefore: $walletBefore,
                walletAfter: $renewed ? round($walletBefore - $freshTotal, 2) : $walletBefore,
                quote: $freshQuote->toArray(),
                device: $devicePayload,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function activateDevice(string $serial, array $options = [], bool $dryRun = true): StartekActivationResultData
    {
        $this->assertLiveAllowed();
        $normalized = $this->normalizeSerial($serial);
        if ($normalized === null) {
            throw new InvalidArgumentException('Serial number is required.');
        }

        $overrideIneligible = filter_var($options['override_ineligible'] ?? false, FILTER_VALIDATE_BOOL);
        $invoiceReference = trim((string) ($options['invoice_reference'] ?? ''));

        $device = $this->lookupDevice($normalized);
        $devicePayload = $this->devicePayload($device);
        $ineligibility = $this->ineligibilityReason($device);
        $activationAllowed = $ineligibility === null || $overrideIneligible;

        $filterFields = [
            'txtSrnoList' => $normalized,
            'btnFilter' => 'Check serial numbers',
        ];
        $activateFields = [
            'txtInvoice' => $invoiceReference !== '' ? $invoiceReference : '[INVOICE_REF_REQUIRED]',
            'btnActivate' => 'Activate valid devices',
        ];

        if ($dryRun) {
            $status = StartekActivationResultData::STATUS_PREVIEW;
            $message = 'Dry-run preview only — no ACPL activation POST will be sent.';
            if (! $activationAllowed && $ineligibility !== null) {
                $status = $ineligibility;
                $message = $this->ineligibilityMessage($ineligibility);
            }

            return new StartekActivationResultData(
                serial: $normalized,
                status: $status,
                oemReference: null,
                validityDate: $device->validityDate,
                message: $message,
                dryRun: true,
                previewFormFields: [
                    'path' => self::ACTIVATION_PATH,
                    'step_one' => $filterFields,
                    'step_two' => $activateFields,
                ],
                device: $devicePayload,
                activationAllowed: $activationAllowed,
            );
        }

        if (! $this->configuration->isActivationEnabled()) {
            throw new StartekAcplDisabledException('Startek ACPL device activation is disabled.');
        }

        if (! $activationAllowed) {
            return new StartekActivationResultData(
                serial: $normalized,
                status: $ineligibility ?? StartekActivationResultData::STATUS_INELIGIBLE,
                oemReference: null,
                validityDate: $device->validityDate,
                message: $this->ineligibilityMessage($ineligibility ?? StartekActivationResultData::STATUS_INELIGIBLE),
                dryRun: false,
                device: $devicePayload,
                activationAllowed: false,
            );
        }

        if ($invoiceReference === '') {
            throw new InvalidArgumentException('Customer invoice reference is required for live activation.');
        }

        $lock = Cache::lock('startek.acpl.activate.'.$normalized, 60);
        if (! $lock->get()) {
            throw new StartekAcplActivationInProgressException(
                'An activation request for this serial is already in progress. Please wait and try again.',
            );
        }

        try {
            $page = $this->transport->getPage(self::ACTIVATION_PATH);
            $stepOneFields = $this->formBuilder->buildFreshSubmission($page, $filterFields);
            $reviewHtml = $this->transport->postForm(self::ACTIVATION_PATH, $stepOneFields);

            $stepTwoFields = $this->formBuilder->buildFreshSubmission($reviewHtml, [
                'txtInvoice' => $invoiceReference,
                'btnActivate' => 'Activate valid devices',
            ]);
            $resultHtml = $this->transport->postForm(self::ACTIVATION_PATH, $stepTwoFields);

            $parsed = $this->activationParser->parseActivationResponse($resultHtml, $normalized, dryRun: false);
            Cache::forget(self::WALLET_CACHE_KEY);

            return new StartekActivationResultData(
                serial: $parsed->serial,
                status: $parsed->status,
                oemReference: $parsed->oemReference,
                validityDate: $parsed->validityDate ?? $device->validityDate,
                message: $parsed->message,
                dryRun: false,
                previewFormFields: StartekLogRedactor::redactContext([
                    'invoice_reference' => $invoiceReference,
                ]),
                device: $devicePayload,
                activationAllowed: true,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function devicePayload(StartekDeviceInfoData $device): array
    {
        return [
            'serial' => $device->serial,
            'device_code' => $device->deviceCode,
            'firmware' => $device->firmware,
            'validity_date' => $device->validityDate,
            'warranty_date' => $device->warrantyDate,
            'is_blocked' => $device->isBlocked,
            'last_registration' => $device->lastRegistration,
        ];
    }

    private function ineligibilityReason(StartekDeviceInfoData $device): ?string
    {
        if ($device->isBlocked) {
            return StartekActivationResultData::STATUS_BLOCKED;
        }

        if ($device->validityDate !== null) {
            try {
                $validUntil = Carbon::createFromFormat('Y-m-d', $device->validityDate)?->startOfDay();
                if ($validUntil !== null && $validUntil->gte(now()->startOfDay())) {
                    return StartekActivationResultData::STATUS_ALREADY_ACTIVE;
                }
            } catch (\Throwable) {
                // Ignore unparsable validity — ACPL review step remains authoritative.
            }
        }

        if ($this->hasPriorActivation($device)) {
            return StartekActivationResultData::STATUS_RENEWAL_REQUIRED;
        }

        return null;
    }

    private function hasPriorActivation(StartekDeviceInfoData $device): bool
    {
        $warranty = trim((string) ($device->warrantyDate ?? ''));
        $lastRegistration = trim((string) ($device->lastRegistration ?? ''));

        return $warranty !== '' || $lastRegistration !== '';
    }

    private function ineligibilityMessage(string $status): string
    {
        return match ($status) {
            StartekActivationResultData::STATUS_BLOCKED => 'Device is blocked on ACPL and cannot be activated.',
            StartekActivationResultData::STATUS_ALREADY_ACTIVE => 'Device already has active validity and does not need activation.',
            StartekActivationResultData::STATUS_RENEWAL_REQUIRED => 'Device was already activated on ACPL. Use RD Service Renewal (Phase 3) instead of first-time Device Activation.',
            default => 'Device is not eligible for activation.',
        };
    }

    private function validityDateExtended(?string $newValidityDate, ?string $previousValidityDate): bool
    {
        if ($newValidityDate === null || $previousValidityDate === null) {
            return false;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $newValidityDate) !== 1
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $previousValidityDate) !== 1) {
            return false;
        }

        return $newValidityDate > $previousValidityDate;
    }

    private function renewalMessageIsSuccess(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'subscription done successfully')
            || str_contains($lower, 'subscription extended')
            || str_contains($lower, 'validity extended')
            || str_contains($lower, 'renewal successful')
            || (str_contains($lower, 'successfully') && (str_contains($lower, 'extend') || str_contains($lower, 'renew')));
    }

    private function renewalBlockReason(
        StartekDeviceInfoData $device,
        StartekRenewalQuoteData $quote,
        StartekWalletSummaryData $wallet,
    ): ?string {
        if ($device->isBlocked === true) {
            return 'Device is blocked on ACPL and cannot be renewed.';
        }

        if (($quote->selfCount + $quote->otherCount) < 1) {
            return 'Serial not eligible for selected renewal plan on ACPL.';
        }

        if (round($quote->totalPayable, 2) <= 0) {
            return 'ACPL renewal quote has no payable amount.';
        }

        if (round($wallet->availableCredit, 2) < round($quote->totalPayable, 2)) {
            return 'Insufficient ACPL wallet balance.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $quote
     * @param  array<string, mixed>|null  $device
     */
    private function makeRenewalResult(
        string $serial,
        string $plan,
        string $status,
        string $message,
        bool $dryRun,
        bool $renewalAllowed,
        ?string $oemReference = null,
        ?string $previousValidityDate = null,
        ?string $newValidityDate = null,
        float $totalPayable = 0.0,
        ?float $walletBefore = null,
        ?float $walletAfter = null,
        ?string $previewToken = null,
        ?array $quote = null,
        ?array $device = null,
    ): StartekRenewalResultData {
        return new StartekRenewalResultData(
            serial: $serial,
            plan: $plan,
            status: $status,
            oemReference: $oemReference,
            previousValidityDate: $previousValidityDate,
            newValidityDate: $newValidityDate,
            totalPayable: $totalPayable,
            walletBefore: $walletBefore,
            walletAfter: $walletAfter,
            message: $message,
            dryRun: $dryRun,
            renewalAllowed: $renewalAllowed,
            previewToken: $previewToken,
            quote: $quote,
            device: $device,
        );
    }

    private function issueRenewalPreviewToken(
        string $serial,
        string $plan,
        float $totalPayable,
        string $orderReference,
        int $userId,
    ): string {
        $nonce = Str::random(40);
        $payload = [
            'serial' => $serial,
            'plan' => $plan,
            'total_payable' => round($totalPayable, 2),
            'order_reference' => $orderReference,
            'user_id' => $userId,
        ];
        $signature = $this->renewalPreviewSignature($nonce, $payload);
        Cache::put(
            self::RENEWAL_PREVIEW_CACHE_PREFIX.$nonce,
            $payload + ['signature' => $signature],
            now()->addSeconds(self::RENEWAL_PREVIEW_TTL_SECONDS),
        );

        return $nonce.'.'.$signature;
    }

    /**
     * @return array{serial: string, plan: string, total_payable: float, order_reference: string, user_id: int}
     */
    private function readRenewalPreviewToken(
        string $token,
        string $serial,
        string $plan,
        int $userId,
        string $orderReference,
    ): array {
        $parsed = $this->parseRenewalPreviewToken($token);
        $cached = Cache::get(self::RENEWAL_PREVIEW_CACHE_PREFIX.$parsed['nonce']);
        if (! is_array($cached)) {
            throw new InvalidArgumentException('Preview token is invalid or expired.');
        }

        $payload = [
            'serial' => (string) ($cached['serial'] ?? ''),
            'plan' => (string) ($cached['plan'] ?? ''),
            'total_payable' => round((float) ($cached['total_payable'] ?? 0), 2),
            'order_reference' => (string) ($cached['order_reference'] ?? ''),
            'user_id' => (int) ($cached['user_id'] ?? 0),
        ];
        $expected = $this->renewalPreviewSignature($parsed['nonce'], $payload);
        $storedSignature = (string) ($cached['signature'] ?? '');
        if (! hash_equals($expected, $parsed['signature']) || ! hash_equals($expected, $storedSignature)) {
            throw new InvalidArgumentException('Preview token is invalid or expired.');
        }

        if ($payload['serial'] !== $serial
            || $payload['plan'] !== $plan
            || $payload['user_id'] !== $userId
            || $payload['order_reference'] !== $orderReference) {
            throw new InvalidArgumentException('Preview token does not match this renewal request.');
        }

        return $payload;
    }

    private function consumeRenewalPreviewToken(string $token): void
    {
        $parsed = $this->parseRenewalPreviewToken($token);
        Cache::forget(self::RENEWAL_PREVIEW_CACHE_PREFIX.$parsed['nonce']);
    }

    /**
     * @return array{nonce: string, signature: string}
     */
    private function parseRenewalPreviewToken(string $token): array
    {
        $parts = explode('.', $token, 2);
        $nonce = $parts[0] ?? '';
        $signature = $parts[1] ?? '';
        if (strlen($nonce) !== 40 || strlen($signature) !== 64) {
            throw new InvalidArgumentException('Preview token is invalid or expired.');
        }

        return [
            'nonce' => $nonce,
            'signature' => $signature,
        ];
    }

    /**
     * @param  array{serial: string, plan: string, total_payable: float, order_reference: string, user_id: int}  $payload
     */
    private function renewalPreviewSignature(string $nonce, array $payload): string
    {
        $canonical = implode('|', [
            $nonce,
            $payload['serial'],
            $payload['plan'],
            number_format($payload['total_payable'], 2, '.', ''),
            $payload['order_reference'],
            (string) $payload['user_id'],
        ]);

        return hash_hmac('sha256', $canonical, (string) config('app.key'));
    }

    private function maybeDispatchWalletLowBalanceAlert(float $balance): void
    {
        $threshold = (float) config('operational_role_alerts.acpl_wallet_low_threshold', 5000);
        if ($balance >= $threshold) {
            return;
        }

        try {
            app(OperationalAlertHooks::class)->acplLowBalance($balance, $threshold);
        } catch (\Throwable) {
            // Best-effort alert only.
        }
    }

    private function assertLiveAllowed(): void
    {
        if (! $this->configuration->isEnabled()) {
            throw new StartekAcplDisabledException('Startek ACPL integration is disabled.');
        }

        if (! $this->configuration->isConfigured()) {
            throw new StartekAcplDisabledException('Startek ACPL credentials are not configured.');
        }
    }

    private function normalizeSerial(string $serial): ?string
    {
        $trimmed = Str::upper(trim($serial));

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizePlan(string $plan): string
    {
        $normalized = Str::upper(trim($plan));
        if (! in_array($normalized, ['1Y', '2Y', '1W'], true)) {
            throw new InvalidArgumentException('Plan must be one of 1Y, 2Y, or 1W.');
        }

        return $normalized;
    }
}
