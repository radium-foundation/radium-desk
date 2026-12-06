<?php

namespace App\Services\OrderLookup;

use App\Services\RadiumBox\RadiumBoxClient;
use App\Services\RadiumBox\RadiumBoxOrderEnrichment;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentFetchResult;
use App\Services\RdService\RdServiceClient;
use App\Services\RdService\RdServiceFetchResult;
use App\Services\StatutoryInvoice\Data\RadiumBoxServiceCommerceLookup;
use App\Services\StatutoryInvoice\RadiumBoxServiceCommerceLookupMapper;
use App\Support\BusinessOrderId;
use Illuminate\Validation\ValidationException;

class OrderEnrichmentLookupService
{
    /**
     * Request-scoped spoke results, including not-found and retriable failures.
     *
     * @var array<string, RdServiceFetchResult|null>
     */
    private array $spokeFetchesByOrderId = [];

    /**
     * Interactive lookups in one request share one spoke or admin fetch.
     *
     * @var array<string, RadiumBoxOrderEnrichment|null>
     */
    private array $interactiveEnrichmentByOrderId = [];

    public function __construct(
        private readonly RdServiceClient $rdServiceClient,
        private readonly RadiumBoxClient $radiumBoxClient,
        private readonly SpokeOrderClientFactory $spokes,
        private readonly RadiumBoxServiceCommerceLookupMapper $serviceCommerceMapper,
    ) {}

    /**
     * Interactive agent lookup: intake, global-search fallback, legacy import.
     *
     * Production default does not call Old Admin. Spokes are tried in ownership
     * order. Admin is used only when RADIUMBOX_ADMIN_FALLBACK_ENABLED is true.
     */
    public function fetchInteractive(string $orderId): ?RadiumBoxOrderEnrichment
    {
        $key = trim($orderId);

        if (array_key_exists($key, $this->interactiveEnrichmentByOrderId)) {
            return $this->interactiveEnrichmentByOrderId[$key];
        }

        $enrichment = $this->fetchInteractiveUncached($orderId);
        $this->interactiveEnrichmentByOrderId[$key] = $enrichment;

        return $enrichment;
    }

    private function fetchInteractiveUncached(string $orderId): ?RadiumBoxOrderEnrichment
    {
        $spokeFetch = $this->fetchFromSpokes($orderId);

        if ($this->rdServiceUsable($spokeFetch)) {
            return $spokeFetch->enrichment;
        }

        if ($spokeFetch !== null && $spokeFetch->retriable && ! $this->adminFallbackEnabled()) {
            return null;
        }

        if ($this->adminFallbackEnabled()) {
            return $this->radiumBoxClient->fetchOrderEnrichment($orderId);
        }

        return null;
    }

    /**
     * Background lookup with retry semantics.
     *
     * Spoke 429/5xx/timeout are retriable and do not call Admin. Skip / 401 /
     * 404 try the next spoke. Admin is last and only when explicitly enabled.
     */
    public function fetchForBackgroundSync(string $orderId): RadiumBoxOrderEnrichmentFetchResult
    {
        $spokeFetch = $this->fetchFromSpokes($orderId);

        if ($spokeFetch !== null && $spokeFetch->retriable) {
            return $this->toRadiumBoxFetchResult($spokeFetch);
        }

        if ($this->rdServiceUsable($spokeFetch)) {
            return $this->toRadiumBoxFetchResult($spokeFetch);
        }

        if ($this->adminFallbackEnabled()) {
            return $this->radiumBoxClient->fetchOrderEnrichmentForBackgroundSync($orderId);
        }

        if ($spokeFetch !== null) {
            return $this->toRadiumBoxFetchResult($spokeFetch);
        }

        return new RadiumBoxOrderEnrichmentFetchResult(
            retriable: false,
            errorMessage: 'No authoritative order source is configured for this identifier.',
            errorType: 'unsupported_source',
        );
    }

    public function fetchFromSpokes(string $orderId): ?RdServiceFetchResult
    {
        $key = trim($orderId);

        if (array_key_exists($key, $this->spokeFetchesByOrderId)) {
            return $this->spokeFetchesByOrderId[$key];
        }

        $last = null;

        if ($this->rdServiceClient->isEligible($orderId)) {
            $last = $this->rdServiceClient->fetch($orderId);
            if ($last->retriable || $this->rdServiceUsable($last)) {
                return $this->spokeFetchesByOrderId[$key] = $last;
            }
        }

        foreach ($this->spokes->configured() as $client) {
            if (! $client->isEligible($orderId)) {
                continue;
            }

            $last = $client->fetch($orderId);
            if ($last->retriable || $this->rdServiceUsable($last)) {
                return $this->spokeFetchesByOrderId[$key] = $last;
            }
        }

        return $this->spokeFetchesByOrderId[$key] = $last;
    }

    public function fetchRadiumBoxServiceCommerce(string $orderId): RadiumBoxServiceCommerceLookup
    {
        if (! BusinessOrderId::isRadiumBoxService($orderId)) {
            throw ValidationException::withMessages([
                'order_id' => 'Only RadiumBox RB* service orders have a radiumbox.com service commerce lookup.',
            ]);
        }

        foreach ($this->spokes->configured() as $client) {
            if ($client->source() !== 'radiumbox_com' || ! $client->isEligible($orderId)) {
                continue;
            }

            $payload = $client->fetchPayload($orderId);
            if (! is_array($payload)) {
                throw ValidationException::withMessages([
                    'service_commerce' => 'RadiumBox service lookup returned a non-JSON response.',
                ]);
            }

            return $this->serviceCommerceMapper->map($payload, $orderId);
        }

        throw ValidationException::withMessages([
            'service_commerce' => 'RadiumBox storefront service lookup is not configured for this order.',
        ]);
    }

    private function adminFallbackEnabled(): bool
    {
        return (bool) config('order_lookup.admin_fallback_enabled', false)
            || (bool) config('radiumbox.admin_fallback_enabled', false);
    }

    private function rdServiceUsable(?RdServiceFetchResult $fetch): bool
    {
        return $fetch !== null
            && $fetch->succeeded()
            && $fetch->enrichment !== null
            && $fetch->enrichment->hasLegacyPreviewData();
    }

    private function toRadiumBoxFetchResult(RdServiceFetchResult $fetch): RadiumBoxOrderEnrichmentFetchResult
    {
        return new RadiumBoxOrderEnrichmentFetchResult(
            retriable: $fetch->retriable,
            enrichment: $fetch->enrichment,
            errorMessage: $fetch->errorMessage,
            errorType: $fetch->errorType,
            httpStatus: $fetch->httpStatus,
            retryAfterSeconds: $fetch->retryAfterSeconds,
            provider: RdServiceFetchResult::PROVIDER,
        );
    }
}
