<?php

namespace App\Services\Oem\Startek;

use App\Services\Oem\Startek\Data\StartekActivationResultData;
use App\Services\Oem\Startek\Data\StartekDeviceInfoData;
use App\Services\Oem\Startek\Data\StartekRenewalQuoteData;
use App\Services\Oem\Startek\Data\StartekWalletSummaryData;
use App\Services\Oem\Startek\Exceptions\StartekAcplActivationInProgressException;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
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

        return null;
    }

    private function ineligibilityMessage(string $status): string
    {
        return match ($status) {
            StartekActivationResultData::STATUS_BLOCKED => 'Device is blocked on ACPL and cannot be activated.',
            StartekActivationResultData::STATUS_ALREADY_ACTIVE => 'Device already has active validity and does not need activation.',
            default => 'Device is not eligible for activation.',
        };
    }

    private function maybeDispatchWalletLowBalanceAlert(float $balance): void
    {
        $threshold = (float) config('operational_role_alerts.acpl_wallet_low_threshold', 5000);
        if ($balance >= $threshold) {
            return;
        }

        try {
            app(\App\Services\Notifications\OperationalAlertHooks::class)->acplLowBalance($balance, $threshold);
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