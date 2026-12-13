<?php

namespace App\Services\Oem\Startek;

use App\Services\Oem\Startek\Data\StartekDeviceInfoData;
use App\Services\Oem\Startek\Data\StartekRenewalQuoteData;
use App\Services\Oem\Startek\Data\StartekWalletSummaryData;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StartekAcplAdapterService
{
    private const DEVICE_INFO_PATH = '/AcplPurchase/OemDeviceInformation.aspx';

    private const SUBSCRIPTION_PATH = '/AcplPurchase/OemSubscriptionExtension.aspx';

    private const WALLET_CACHE_KEY = 'startek.acpl.wallet.summary';

    public function __construct(
        private readonly StartekAdapterConfiguration $configuration,
        private readonly StartekAcplWebFormsTransport $transport,
        private readonly StartekViewStateFormBuilder $formBuilder,
        private readonly StartekDeviceInformationParser $deviceParser,
        private readonly StartekSubscriptionExtensionParser $subscriptionParser,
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