<?php

namespace App\Services\Shipping;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Services\Shipping\Data\ShiprocketAwbResult;
use App\Services\Shipping\Data\ShiprocketCancelResult;
use App\Services\Shipping\Data\ShiprocketCourierOption;
use App\Services\Shipping\Data\ShiprocketCourierOptionsRequest;
use App\Services\Shipping\Data\ShiprocketCourierOptionsResult;
use App\Services\Shipping\Data\ShiprocketCreateOrderRequest;
use App\Services\Shipping\Data\ShiprocketCreateOrderResult;
use App\Services\Shipping\Data\ShiprocketDocumentResult;
use App\Services\Shipping\Data\ShiprocketPickupResult;
use App\Services\Shipping\Data\ShiprocketSearchResult;
use App\Services\Shipping\Data\ShiprocketTokenResult;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\Data\ShiprocketWalletBalanceResult;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Production-capable Shiprocket HTTP adapter. Not bound unless shipping is
 * enabled, provider is shiprocket, http_enabled is true, and credentials exist.
 * Isolated one-order fulfilment may instantiate this in-process only.
 */
final class HttpShiprocketGateway implements ShiprocketGateway
{
    private const TOKEN_CACHE_PREFIX = 'shipping:shiprocket:token:';

    private const AUTH_LOCK_PREFIX = 'shipping:shiprocket:auth-lock:';

    private const AUTH_LOCK_SECONDS = 20;

    private const AUTH_LOCK_WAIT_SECONDS = 5;

    private ?string $token = null;

    private ?string $auditOperation = null;

    /** @var array{method: string, path: string, status: int, json: array<string, mixed>}|null */
    private ?array $lastHttpExchange = null;

    public function __construct(private ?ShiprocketApiAuditor $apiAuditor = null) {}

    public function provider(): string
    {
        return 'shiprocket';
    }

    public function acquireToken(): ShiprocketTokenResult
    {
        $this->assertConfigured();

        $cached = $this->readCachedToken();
        if ($cached !== null) {
            $this->token = $cached['token'];

            return new ShiprocketTokenResult(
                token: $cached['token'],
                ttlSeconds: $cached['ttl_seconds'],
            );
        }

        try {
            return $this->authenticateSerialized();
        } catch (ShiprocketNonRetryableException) {
            $this->forgetCachedToken();
            throw new ShiprocketNonRetryableException('Shiprocket authentication failed.');
        }
    }

    public function createOrder(ShiprocketCreateOrderRequest $request): ShiprocketCreateOrderResult
    {
        return $this->withAuditOperation('create_order', function () use ($request): ShiprocketCreateOrderResult {
            try {
                $response = $this->send('post', '/orders/create/adhoc', $request->toAdhocPayload());
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketCreateOrderResult(
                    provider: $this->provider(),
                    status: 'failed',
                    correlationId: $request->correlationId,
                    error: $exception->getMessage(),
                    retryable: true,
                );
            }

            $json = $response['json'];
            $orderId = $this->scalar($json['order_id'] ?? $json['payload']['order_id'] ?? null);
            $shipmentId = $this->scalar($json['shipment_id'] ?? $json['payload']['shipment_id'] ?? null);

            if ($orderId === null || $shipmentId === null) {
                return new ShiprocketCreateOrderResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    correlationId: $request->correlationId,
                    error: $this->errorMessage($json, 'Shiprocket rejected shipment create.', $response['status']),
                    retryable: false,
                );
            }

            return new ShiprocketCreateOrderResult(
                provider: $this->provider(),
                status: 'created',
                externalOrderId: $orderId,
                externalShipmentId: $shipmentId,
                correlationId: $request->correlationId,
                awb: $this->scalar($json['awb_code'] ?? $json['awb'] ?? null),
            );
        });
    }

    public function searchOrders(string $search): ShiprocketSearchResult
    {
        return $this->withAuditOperation('search_orders', function () use ($search): ShiprocketSearchResult {
            try {
                $response = $this->send('get', '/orders', ['search' => $search]);
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketSearchResult(
                    provider: $this->provider(),
                    found: false,
                    merchantOrderId: $search,
                    error: $exception->getMessage(),
                    retryable: true,
                );
            }

            $row = $this->firstSearchRow($response['json'], $search);
            if ($row === null) {
                return new ShiprocketSearchResult(
                    provider: $this->provider(),
                    found: false,
                    merchantOrderId: $search,
                );
            }

            $shipment = $this->firstArray($row['shipments'] ?? $row['shipment'] ?? null);

            return new ShiprocketSearchResult(
                provider: $this->provider(),
                found: true,
                externalOrderId: $this->scalar($row['id'] ?? $row['order_id'] ?? null),
                externalShipmentId: $this->scalar($shipment['id'] ?? $row['shipment_id'] ?? null),
                merchantOrderId: $this->scalar($row['channel_order_id'] ?? $row['order_id'] ?? $search) ?? $search,
                status: $this->scalar($row['status'] ?? $shipment['status'] ?? null),
                awb: $this->scalar($shipment['awb'] ?? $row['awb'] ?? $row['awb_code'] ?? null),
                courierId: $this->scalar($shipment['courier_id'] ?? $row['courier_id'] ?? null),
                courierName: $this->scalar($shipment['courier'] ?? $row['courier_name'] ?? null),
            );
        });
    }

    public function listCourierOptions(ShiprocketCourierOptionsRequest $request): ShiprocketCourierOptionsResult
    {
        return $this->withAuditOperation('list_courier_options', function () use ($request): ShiprocketCourierOptionsResult {
            try {
                $response = $this->send('get', '/courier/serviceability/', $request->toQuery());
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketCourierOptionsResult(
                    provider: $this->provider(),
                    status: 'failed',
                    error: $exception->getMessage(),
                    retryable: true,
                );
            } catch (ShiprocketNonRetryableException $exception) {
                return new ShiprocketCourierOptionsResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $exception->getMessage(),
                    retryable: false,
                );
            }

            return $this->courierOptionsFromJson($response['json']);
        });
    }

    public function assignAwb(string $externalShipmentId, ?string $courierId = null): ShiprocketAwbResult
    {
        return $this->withAuditOperation('assign_awb', function () use ($externalShipmentId, $courierId): ShiprocketAwbResult {
            $body = ['shipment_id' => $externalShipmentId];
            if ($courierId !== null && trim($courierId) !== '') {
                $body['courier_id'] = $courierId;
            }

            return $this->executeAssignAwbPost($body, 'assigned');
        });
    }

    public function reassignCourierAwb(string $externalShipmentId, ?string $courierId = null): ShiprocketAwbResult
    {
        return $this->withAuditOperation('reassign_courier_awb', function () use ($externalShipmentId, $courierId): ShiprocketAwbResult {
            $body = [
                'shipment_id' => $externalShipmentId,
                'status' => 'reassign',
            ];
            if ($courierId !== null && trim($courierId) !== '') {
                $body['courier_id'] = $courierId;
            }

            return $this->executeAssignAwbPost($body, 'reassigned');
        });
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function executeAssignAwbPost(array $body, string $successStatus): ShiprocketAwbResult
    {
        try {
            $response = $this->send('post', '/courier/assign/awb', $body);
        } catch (ShiprocketRetryableException $exception) {
            return new ShiprocketAwbResult(
                provider: $this->provider(),
                status: 'failed',
                error: $exception->getMessage(),
                retryable: true,
            );
        } catch (ShiprocketNonRetryableException $exception) {
            return new ShiprocketAwbResult(
                provider: $this->provider(),
                status: 'rejected',
                error: $exception->getMessage(),
                retryable: false,
            );
        }

        return $this->awbResultFromAssignAwbResponse($response['json'], $successStatus);
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function awbResultFromAssignAwbResponse(array $json, string $successStatus): ShiprocketAwbResult
    {
        $assignStatus = $json['awb_assign_status'] ?? null;
        if ($assignStatus !== null && (int) $assignStatus !== 1) {
            $data = $this->firstArray($json['response']['data'] ?? $json['data'] ?? []);
            $nestedError = $this->scalar($data['awb_assign_error'] ?? $data['error'] ?? null);

            return new ShiprocketAwbResult(
                provider: $this->provider(),
                status: 'rejected',
                error: $nestedError ?? $this->errorMessage($json, 'Shiprocket rejected AWB assignment.'),
                retryable: false,
            );
        }

        $data = $this->firstArray($json['response']['data'] ?? $json['data'] ?? $json);
        $awb = $this->scalar($data['awb_code'] ?? $data['awb'] ?? $json['awb_code'] ?? null);
        if ($awb === null) {
            return new ShiprocketAwbResult(
                provider: $this->provider(),
                status: 'ambiguous',
                error: $this->errorMessage($json, 'Shiprocket assign/awb response did not include an AWB code.'),
                retryable: false,
            );
        }

        return new ShiprocketAwbResult(
            provider: $this->provider(),
            status: $successStatus,
            awb: $awb,
            courierId: $this->scalar($data['courier_company_id'] ?? $data['courier_id'] ?? null),
            courierName: $this->scalar($data['courier_name'] ?? null),
        );
    }

    public function requestPickup(string $externalShipmentId): ShiprocketPickupResult
    {
        return $this->withAuditOperation('request_pickup', function () use ($externalShipmentId): ShiprocketPickupResult {
            try {
                $response = $this->send('post', '/courier/generate/pickup', [
                    'shipment_id' => [$externalShipmentId],
                ], true, false);
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketPickupResult(
                    provider: $this->provider(),
                    status: 'failed',
                    error: $exception->getMessage(),
                    retryable: true,
                );
            } catch (ShiprocketNonRetryableException $exception) {
                return new ShiprocketPickupResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $exception->getMessage(),
                    retryable: false,
                );
            }

            if (ShiprocketAlreadyQueuedPickup::matchesHttp($response['status'], $response['json'])) {
                return new ShiprocketPickupResult(
                    provider: $this->provider(),
                    status: 'already_requested',
                    error: $this->errorMessage($response['json'], 'Already in Pickup Queue', $response['status']),
                    alreadyQueued: true,
                );
            }

            if ($response['status'] >= 400) {
                return new ShiprocketPickupResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $this->errorMessage($response['json'], 'Shiprocket rejected pickup generation.', $response['status']),
                    retryable: false,
                );
            }

            return new ShiprocketPickupResult(
                provider: $this->provider(),
                status: 'requested',
            );
        });
    }

    public function generateLabel(string $externalShipmentId): ShiprocketDocumentResult
    {
        return $this->generateLabelBatch([$externalShipmentId]);
    }

    /**
     * @param  list<string>  $externalShipmentIds
     */
    public function generateLabelBatch(array $externalShipmentIds): ShiprocketDocumentResult
    {
        return $this->withAuditOperation('generate_label', function () use ($externalShipmentIds): ShiprocketDocumentResult {
            if ($externalShipmentIds === []) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: 'Shiprocket label generation requires at least one shipment id.',
                    retryable: false,
                );
            }

            try {
                $response = $this->send('post', '/courier/generate/label', [
                    'shipment_id' => array_map(
                        fn (string $externalShipmentId): int => $this->providerNumericId($externalShipmentId),
                        $externalShipmentIds,
                    ),
                ]);
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'failed',
                    error: $exception->getMessage(),
                    retryable: true,
                );
            } catch (ShiprocketNonRetryableException $exception) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $exception->getMessage(),
                    retryable: false,
                );
            }

            $url = $this->scalar($response['json']['label_url'] ?? null);
            if ($url === null) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $this->labelGenerationErrorMessage($response['json']),
                    retryable: false,
                );
            }

            return new ShiprocketDocumentResult(
                provider: $this->provider(),
                status: 'generated',
                url: $url,
            );
        });
    }

    public function generateManifest(string $externalShipmentId): ShiprocketDocumentResult
    {
        return $this->generateManifestBatch([$externalShipmentId]);
    }

    /**
     * @param  list<string>  $externalShipmentIds
     */
    public function generateManifestBatch(array $externalShipmentIds): ShiprocketDocumentResult
    {
        return $this->withAuditOperation('generate_manifest', function () use ($externalShipmentIds): ShiprocketDocumentResult {
            if ($externalShipmentIds === []) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: 'Shiprocket manifest generation requires at least one shipment id.',
                    retryable: false,
                );
            }

            try {
                $response = $this->send('post', '/manifests/generate', [
                    'shipment_id' => array_map(
                        fn (string $externalShipmentId): int => $this->providerNumericId($externalShipmentId),
                        $externalShipmentIds,
                    ),
                ]);
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'failed',
                    error: $exception->getMessage(),
                    retryable: true,
                );
            } catch (ShiprocketNonRetryableException $exception) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $exception->getMessage(),
                    retryable: false,
                );
            }

            $json = $response['json'];
            $url = $this->scalar($json['manifest_url'] ?? $json['payload']['manifest_url'] ?? null);
            $documentId = $this->scalar($json['manifest_id'] ?? $json['payload']['manifest_id'] ?? null);

            if ($url === null && $documentId === null) {
                return new ShiprocketDocumentResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $this->errorMessage($json, 'Shiprocket did not return a manifest URL or id.'),
                    retryable: false,
                );
            }

            return new ShiprocketDocumentResult(
                provider: $this->provider(),
                status: 'generated',
                url: $url,
                documentId: $documentId,
            );
        });
    }

    /**
     * @param  list<int|string>  $externalOrderIds
     * @return array{manifest_url: string}
     */
    public function printManifestBatch(array $externalOrderIds): array
    {
        return $this->withAuditOperation('print_manifest', function () use ($externalOrderIds): array {
            $orderIds = $this->normalizePrintOrderIds($externalOrderIds);

            $response = $this->send('post', '/manifests/print', [
                'order_ids' => $orderIds,
            ]);

            $json = $response['json'];
            $nested = is_array($json['payload'] ?? null) ? $json['payload'] : [];
            $url = $this->scalar($json['manifest_url'] ?? $nested['manifest_url'] ?? null);
            if ($url === null || filter_var($url, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($url), 'https://')) {
                throw new ShiprocketNonRetryableException('Shiprocket did not return a manifest URL.');
            }

            return ['manifest_url' => $url];
        });
    }

    public function printInvoice(string $externalShipmentId): ShiprocketDocumentResult
    {
        $response = $this->send('get', '/orders/print/invoice', [
            'ids' => [$externalShipmentId],
        ]);

        return new ShiprocketDocumentResult(
            provider: $this->provider(),
            status: 'generated',
            url: $this->scalar($response['json']['invoice_url'] ?? null),
        );
    }

    public function trackByAwb(string $awb): ShiprocketTrackResult
    {
        return $this->withAuditOperation('track_awb', function () use ($awb): ShiprocketTrackResult {
            $response = $this->send('get', '/courier/track/awb/'.$awb);
            $tracking = $this->firstArray($response['json']['tracking_data'] ?? $response['json']);
            $parsed = ShiprocketTrackPayloadParser::parse($tracking);

            return new ShiprocketTrackResult(
                provider: $this->provider(),
                status: $this->scalar($tracking['shipment_status'] ?? $tracking['status'] ?? 'unknown') ?? 'unknown',
                activities: is_array($tracking['shipment_track'] ?? null) ? $tracking['shipment_track'] : [],
                awb: $awb,
                parsedFields: $parsed,
            );
        });
    }

    public function trackByShipment(string $externalShipmentId, ?string $externalOrderId = null): ShiprocketTrackResult
    {
        return $this->withAuditOperation('track_shipment', function () use ($externalShipmentId, $externalOrderId): ShiprocketTrackResult {
            $orderId = trim((string) $externalOrderId);
            if ($orderId === '') {
                return new ShiprocketTrackResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: 'Shiprocket shipment tracking requires an order id.',
                    retryable: false,
                    externalShipmentId: $externalShipmentId,
                );
            }

            try {
                $response = $this->send('get', '/courier/track', [
                    'shipment_id' => $externalShipmentId,
                    'order_id' => $orderId,
                ]);
            } catch (ShiprocketRetryableException $exception) {
                return new ShiprocketTrackResult(
                    provider: $this->provider(),
                    status: 'failed',
                    error: $exception->getMessage(),
                    retryable: true,
                    externalShipmentId: $externalShipmentId,
                );
            } catch (ShiprocketNonRetryableException $exception) {
                return new ShiprocketTrackResult(
                    provider: $this->provider(),
                    status: 'rejected',
                    error: $exception->getMessage(),
                    retryable: false,
                    externalShipmentId: $externalShipmentId,
                );
            }

            return $this->trackResultFromCourierTrackJson($response['json'], $externalShipmentId);
        });
    }

    public function getWalletBalance(): ShiprocketWalletBalanceResult
    {
        try {
            $response = $this->send('get', '/account/details/wallet-balance');
        } catch (ShiprocketRetryableException $exception) {
            return new ShiprocketWalletBalanceResult(
                provider: $this->provider(),
                status: 'failed',
                error: $exception->getMessage(),
                retryable: true,
                failureKind: 'provider',
            );
        } catch (ShiprocketNonRetryableException $exception) {
            return new ShiprocketWalletBalanceResult(
                provider: $this->provider(),
                status: 'failed',
                error: $exception->getMessage(),
                retryable: false,
                failureKind: $this->walletBalanceFailureKind($exception->getMessage()),
            );
        } catch (ShiprocketDisabledException $exception) {
            return new ShiprocketWalletBalanceResult(
                provider: $this->provider(),
                status: 'failed',
                error: $exception->getMessage(),
                retryable: false,
                failureKind: 'disabled',
            );
        }

        $data = $this->firstArray($response['json']['data'] ?? $response['json']);
        $balanceAmount = $this->normalizeWalletBalanceAmount($data['balance_amount'] ?? null);
        if ($balanceAmount === null) {
            return new ShiprocketWalletBalanceResult(
                provider: $this->provider(),
                status: 'rejected',
                error: $this->errorMessage($response['json'], 'Shiprocket did not return wallet balance.'),
                retryable: false,
                failureKind: 'provider',
            );
        }

        return new ShiprocketWalletBalanceResult(
            provider: $this->provider(),
            status: 'available',
            balanceAmount: $balanceAmount,
        );
    }

    public function cancelOrders(array $externalOrderIds): ShiprocketCancelResult
    {
        $this->send('post', '/orders/cancel', [
            'ids' => array_values($externalOrderIds),
        ]);

        return new ShiprocketCancelResult(
            provider: $this->provider(),
            status: 'cancelled',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, json: array<string, mixed>}
     */
    private function send(
        string $method,
        string $path,
        array $data = [],
        bool $authenticated = true,
        bool $throwOnClientError = true,
    ): array {
        $this->assertConfigured();

        try {
            $request = $this->client();
            if ($authenticated) {
                $request = $request->withToken($this->token());
            }

            $response = $method === 'get'
                ? $request->get($this->url($path), $data)
                : $request->{$method}($this->url($path), $data);
        } catch (ConnectionException $exception) {
            throw new ShiprocketRetryableException(
                'Shiprocket request timed out or could not connect: '.$exception->getMessage(),
            );
        } catch (ShiprocketRetryableException|ShiprocketNonRetryableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new ShiprocketRetryableException('Shiprocket request failed: '.$exception->getMessage());
        }

        $interpreted = $this->interpret($response, $throwOnClientError);
        if ($this->auditOperation !== null && ! str_contains($path, '/auth/login')) {
            $this->lastHttpExchange = [
                'method' => strtoupper($method),
                'path' => $path,
                'status' => $interpreted['status'],
                'json' => $interpreted['json'],
            ];
        }

        return $interpreted;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withAuditOperation(string $operation, callable $callback): mixed
    {
        $startedAt = microtime(true);
        $this->auditOperation = $operation;
        $this->lastHttpExchange = null;
        $domainStatus = null;
        $providerMessage = null;
        $retryable = null;

        try {
            $result = $callback();

            if (is_object($result)) {
                if (property_exists($result, 'status')) {
                    $domainStatus = is_scalar($result->status ?? null) ? (string) $result->status : null;
                }
                if (property_exists($result, 'error')) {
                    $providerMessage = is_scalar($result->error ?? null) ? (string) $result->error : null;
                }
                if (property_exists($result, 'retryable')) {
                    $retryable = (bool) $result->retryable;
                }
            }

            return $result;
        } catch (ShiprocketRetryableException $exception) {
            $providerMessage = $exception->getMessage();
            $retryable = true;
            $domainStatus = 'failed';

            throw $exception;
        } catch (ShiprocketNonRetryableException $exception) {
            $providerMessage = $exception->getMessage();
            $retryable = false;
            $domainStatus = 'rejected';

            throw $exception;
        } finally {
            if ($this->lastHttpExchange !== null) {
                $this->resolveAuditor()->recordOperation(
                    $operation,
                    $this->lastHttpExchange,
                    $startedAt,
                    $domainStatus,
                    $providerMessage,
                    $retryable,
                );
            }
            $this->auditOperation = null;
            $this->lastHttpExchange = null;
        }
    }

    private function resolveAuditor(): ShiprocketApiAuditor
    {
        return $this->apiAuditor ??= app(ShiprocketApiAuditor::class);
    }

    /**
     * @return array{status: int, json: array<string, mixed>}
     */
    private function interpret(Response $response, bool $throwOnClientError = true): array
    {
        $status = $response->status();
        $json = $response->json();
        $payload = is_array($json) ? $json : [];

        if ($status === 429 || $status >= 500) {
            throw new ShiprocketRetryableException(
                $this->errorMessage($payload, 'Shiprocket returned HTTP '.$status, $status),
            );
        }

        if ($status === 401 && $this->token !== null) {
            $this->forgetCachedToken();
            $this->token = null;
            throw new ShiprocketRetryableException('Shiprocket token was rejected. Retry after a fresh login.');
        }

        if ($status >= 400) {
            if (! $throwOnClientError) {
                return ['status' => $status, 'json' => $payload];
            }

            throw new ShiprocketNonRetryableException(
                $this->errorMessage($payload, 'Shiprocket returned HTTP '.$status, $status),
            );
        }

        return ['status' => $status, 'json' => $payload];
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        return $this->acquireToken()->token;
    }

    private function authenticateSerialized(): ShiprocketTokenResult
    {
        try {
            return Cache::lock($this->authLockKey(), self::AUTH_LOCK_SECONDS)
                ->block(self::AUTH_LOCK_WAIT_SECONDS, function (): ShiprocketTokenResult {
                    $cached = $this->readCachedToken();
                    if ($cached !== null) {
                        $this->token = $cached['token'];

                        return new ShiprocketTokenResult(
                            token: $cached['token'],
                            ttlSeconds: $cached['ttl_seconds'],
                        );
                    }

                    return $this->loginAndCache();
                });
        } catch (LockTimeoutException) {
            $cached = $this->readCachedToken();
            if ($cached !== null) {
                $this->token = $cached['token'];

                return new ShiprocketTokenResult(
                    token: $cached['token'],
                    ttlSeconds: $cached['ttl_seconds'],
                );
            }

            return $this->loginAndCache();
        } catch (ShiprocketNonRetryableException|ShiprocketRetryableException|ShiprocketDisabledException $exception) {
            throw $exception;
        } catch (Throwable) {
            return $this->loginAndCache();
        }
    }

    private function loginAndCache(): ShiprocketTokenResult
    {
        $attempts = 1 + max(0, min(2, (int) config('shipping.auth_connect_retries', 1)));
        $last = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $this->performLoginAndCache();
            } catch (ShiprocketRetryableException $exception) {
                $last = $exception;
                if ($attempt === $attempts || ! $this->isConnectivityFailure($exception)) {
                    throw $exception;
                }
            }
        }

        throw $last ?? new ShiprocketRetryableException('Shiprocket authentication failed.');
    }

    private function performLoginAndCache(): ShiprocketTokenResult
    {
        $response = $this->send('post', '/auth/login', [
            'email' => config('shipping.api_email'),
            'password' => config('shipping.api_password'),
        ], authenticated: false);

        $token = trim((string) ($response['json']['token'] ?? ''));
        if ($token === '') {
            throw new ShiprocketNonRetryableException('Shiprocket authentication failed.');
        }

        $ttl = $this->tokenTtlSeconds($response['json']);
        $this->token = $token;
        $this->storeCachedToken($token, $ttl);

        return new ShiprocketTokenResult(token: $token, ttlSeconds: $ttl);
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function tokenTtlSeconds(array $json): int
    {
        foreach (['expires_in', 'expires_in_seconds', 'ttl', 'ttl_seconds'] as $key) {
            $value = $json[$key] ?? null;
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return max(1, (int) config('shipping.token_ttl_seconds', 86400));
    }

    /**
     * @return array{token: string, ttl_seconds: int}|null
     */
    private function readCachedToken(): ?array
    {
        try {
            $payload = Cache::get($this->tokenCacheKey());
        } catch (Throwable) {
            return null;
        }

        if (! is_array($payload)) {
            return null;
        }

        $token = trim((string) ($payload['token'] ?? ''));
        if ($token === '') {
            return null;
        }

        $ttl = (int) ($payload['ttl_seconds'] ?? 0);
        $cachedAt = (int) ($payload['cached_at'] ?? 0);
        $margin = max(0, (int) config('shipping.token_expiry_margin_seconds', 120));

        if ($cachedAt > 0 && $ttl > 0 && (now()->getTimestamp() - $cachedAt) >= max(1, $ttl - $margin)) {
            return null;
        }

        return [
            'token' => $token,
            'ttl_seconds' => $ttl > 0 ? $ttl : max(1, (int) config('shipping.token_ttl_seconds', 86400)),
        ];
    }

    private function storeCachedToken(string $token, int $ttlSeconds): void
    {
        $margin = max(0, (int) config('shipping.token_expiry_margin_seconds', 120));
        $cacheSeconds = $ttlSeconds - $margin;
        if ($cacheSeconds < 1) {
            return;
        }

        try {
            Cache::put($this->tokenCacheKey(), [
                'token' => $token,
                'ttl_seconds' => $ttlSeconds,
                'cached_at' => now()->getTimestamp(),
            ], $cacheSeconds);
        } catch (Throwable) {
            // In-process token still authenticates this request.
        }
    }

    private function forgetCachedToken(): void
    {
        try {
            Cache::forget($this->tokenCacheKey());
        } catch (Throwable) {
            // Best-effort invalidation.
        }
    }

    private function tokenCacheKey(): string
    {
        return self::TOKEN_CACHE_PREFIX.$this->credentialFingerprint();
    }

    private function authLockKey(): string
    {
        return self::AUTH_LOCK_PREFIX.$this->credentialFingerprint();
    }

    private function credentialFingerprint(): string
    {
        $email = trim((string) config('shipping.api_email'));
        $password = (string) config('shipping.api_password');

        return hash('sha256', $email."\0".$password);
    }

    private function isConnectivityFailure(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'could not connect')
            || str_contains($message, 'timed out')
            || str_contains($message, 'resolving timed out')
            || str_contains($message, 'connection timed out');
    }

    private function client(): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->connectTimeout((int) config('shipping.connect_timeout_seconds', 5))
            ->timeout((int) config('shipping.timeout_seconds', 15));
    }

    private function url(string $path): string
    {
        return rtrim((string) config('shipping.base_url'), '/').'/'.ltrim($path, '/');
    }

    private function assertConfigured(): void
    {
        $email = trim((string) config('shipping.api_email'));
        $password = trim((string) config('shipping.api_password'));
        if ($email === '' || $password === '') {
            throw new ShiprocketDisabledException('Shiprocket API credentials are not configured. No HTTP was sent.');
        }
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function trackResultFromCourierTrackJson(array $json, string $externalShipmentId): ShiprocketTrackResult
    {
        $tracking = $this->courierTrackPayloadFromJson($json);
        $activities = is_array($tracking['shipment_track'] ?? null) ? $tracking['shipment_track'] : [];
        $error = trim((string) ($tracking['error'] ?? ''));
        $meaningful = $this->courierTrackActivitiesAreMeaningful($activities);

        if ($error !== '' && ! $meaningful) {
            return new ShiprocketTrackResult(
                provider: $this->provider(),
                status: 'unknown',
                activities: [],
                externalShipmentId: $externalShipmentId,
                error: $this->sanitizeProviderText($error),
                retryable: false,
            );
        }

        $status = $this->scalar($tracking['shipment_status'] ?? $tracking['status'] ?? 'unknown') ?? 'unknown';
        $first = is_array($activities[0] ?? null) ? $activities[0] : [];
        if ($meaningful && isset($first['current_status_id']) && is_numeric($first['current_status_id'])) {
            $status = (string) (int) $first['current_status_id'];
        }

        $parsed = ShiprocketTrackPayloadParser::parse($tracking);

        return new ShiprocketTrackResult(
            provider: $this->provider(),
            status: $status,
            activities: $activities,
            externalShipmentId: $externalShipmentId,
            awb: $this->scalar($first['awb_code'] ?? $first['awb'] ?? $tracking['awb'] ?? $tracking['awb_code'] ?? null),
            error: $error !== '' ? $this->sanitizeProviderText($error) : null,
            parsedFields: $parsed,
        );
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function courierTrackPayloadFromJson(array $json): array
    {
        if (isset($json['tracking_data']) && is_array($json['tracking_data'])) {
            return $json['tracking_data'];
        }

        foreach ($json as $value) {
            if (is_array($value) && isset($value['tracking_data']) && is_array($value['tracking_data'])) {
                return $value['tracking_data'];
            }
        }

        return $this->firstArray($json);
    }

    /**
     * @param  list<array<string, mixed>>  $activities
     */
    private function courierTrackActivitiesAreMeaningful(array $activities): bool
    {
        foreach ($activities as $activity) {
            if (! is_array($activity)) {
                continue;
            }

            $status = trim((string) ($activity['current_status'] ?? $activity['activity'] ?? ''));
            $id = $activity['id'] ?? $activity['shipment_id'] ?? null;
            if ($status === '') {
                continue;
            }

            if (! is_numeric($id) || (int) $id > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>|null
     */
    private function firstSearchRow(array $json, string $search): ?array
    {
        $rows = $json['data'] ?? $json['orders'] ?? null;
        if (! is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $merchant = $this->scalar($row['channel_order_id'] ?? $row['order_id'] ?? null);
            if ($merchant === $search || $this->scalar($row['id'] ?? null) === $search) {
                return $row;
            }
        }

        $first = $rows[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function courierOptionsFromJson(array $json): ShiprocketCourierOptionsResult
    {
        $data = $this->firstArray($json['data'] ?? $json);
        $companies = $data['available_courier_companies'] ?? null;
        if (! is_array($companies)) {
            return new ShiprocketCourierOptionsResult(
                provider: $this->provider(),
                status: 'rejected',
                error: $this->errorMessage($json, 'Shiprocket returned no courier options.'),
                retryable: false,
            );
        }

        $recommendedId = $this->scalar(
            $data['recommended_courier_company_id'] ?? $data['shiprocket_recommended_courier_id'] ?? null,
        );

        $options = [];
        foreach ($companies as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = $this->scalar($row['courier_company_id'] ?? $row['courier_id'] ?? $row['id'] ?? null);
            if ($id === null) {
                continue;
            }

            $rowRecommended = $this->rowIsProviderRecommended($row, $recommendedId, $id);
            $options[] = new ShiprocketCourierOption(
                courierId: $id,
                courierName: $this->scalar($row['courier_name'] ?? $row['name'] ?? null),
                rate: $this->presentNumber($row['freight_charge'] ?? $row['rate'] ?? null),
                coverageCharge: $this->presentNumber($row['coverage_charges'] ?? $row['coverage_charge'] ?? null),
                estimatedDelivery: $this->scalar(
                    $row['etd'] ?? $row['estimated_delivery_days'] ?? $row['estimated_delivery'] ?? null,
                ),
                codAvailable: $this->presentBool($row['cod'] ?? $row['is_cod'] ?? $row['cod_available'] ?? null),
                prepaidAvailable: $this->presentBool($row['prepaid'] ?? $row['is_prepaid'] ?? $row['prepaid_available'] ?? null),
                providerRecommended: $rowRecommended,
                courierType: $this->scalar($row['courier_type'] ?? $row['courierType'] ?? null),
                mode: $this->scalar($row['mode'] ?? $row['shipping_mode'] ?? null),
            );
        }

        $recommendationReturned = $recommendedId !== null;
        foreach ($options as $option) {
            if ($option->providerRecommended) {
                $recommendationReturned = true;
                break;
            }
        }

        return new ShiprocketCourierOptionsResult(
            provider: $this->provider(),
            status: 'listed',
            options: $options,
            recommendedCourierId: $recommendedId,
            recommendationReturned: $recommendationReturned,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function rowIsProviderRecommended(array $row, ?string $recommendedId, string $id): bool
    {
        if ($recommendedId !== null && $recommendedId === $id) {
            return true;
        }

        foreach (['recommended', 'recommended_by_shiprocket', 'is_recommended'] as $key) {
            if (array_key_exists($key, $row) && $this->presentBool($row[$key]) === true) {
                return true;
            }
        }

        return false;
    }

    private function presentNumber(mixed $value): ?string
    {
        if ($value === null || $value === '' || is_array($value) || ! is_numeric($value)) {
            return null;
        }

        return (string) $value;
    }

    private function presentBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return ((int) $value) === 1;
        }

        $text = strtolower(trim((string) $value));

        return match ($text) {
            '1', 'true', 'yes' => true,
            '0', 'false', 'no' => false,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $json
     */
    /**
     * Operator-safe provider message. Field errors are included; tokens and secrets are not.
     *
     * @param  array<string, mixed>  $json
     */
    /**
     * Shiprocket label generation often returns HTTP 200 with label_created=0, an empty
     * label_url, and a top-level string `response` explaining the rejection (not `message`).
     *
     * @param  array<string, mixed>  $json
     */
    private function labelGenerationErrorMessage(array $json): string
    {
        $parts = [];

        $responseText = $this->scalar($json['response'] ?? null);
        if ($responseText !== null) {
            $parts[] = $this->sanitizeProviderText($responseText);
        }

        $labelCreated = $json['label_created'] ?? null;
        if ($labelCreated === 0 || $labelCreated === '0' || $labelCreated === false) {
            $parts[] = 'label_created=0';
        }

        $notCreated = $json['not_created'] ?? null;
        if (is_array($notCreated) && $notCreated !== []) {
            $ids = [];
            foreach ($notCreated as $entry) {
                if (is_scalar($entry)) {
                    $ids[] = trim((string) $entry);
                } elseif (is_array($entry)) {
                    $id = $this->scalar($entry['shipment_id'] ?? $entry['id'] ?? null);
                    $reason = $this->scalar($entry['message'] ?? $entry['reason'] ?? $entry['error'] ?? null);
                    if ($id !== null && $reason !== null) {
                        $ids[] = $id.': '.$this->sanitizeProviderText($reason);
                    } elseif ($id !== null) {
                        $ids[] = $id;
                    }
                }
            }
            if ($ids !== []) {
                $parts[] = 'not_created: '.implode('; ', $ids);
            }
        }

        if ($parts !== []) {
            return implode(' — ', $parts);
        }

        return $this->errorMessage($json, 'Shiprocket did not return a label URL.');
    }

    private function errorMessage(array $json, string $fallback, ?int $httpStatus = null): string
    {
        $parts = [];
        $statusCode = $this->scalar($json['status_code'] ?? null);
        if ($httpStatus !== null && $httpStatus >= 400) {
            $parts[] = 'HTTP '.$httpStatus;
        } elseif ($statusCode !== null) {
            $parts[] = 'status '.$statusCode;
        }

        $summary = null;
        foreach (['message', 'error', 'msg'] as $key) {
            $value = $this->scalar($json[$key] ?? null);
            if ($value !== null) {
                $summary = $this->sanitizeProviderText($value);
                break;
            }
        }
        $parts[] = $summary ?? $fallback;

        $fields = $this->safeFieldErrors($json['errors'] ?? null);
        if ($fields !== '') {
            $parts[] = $fields;
        }

        return implode(' — ', array_values(array_filter($parts)));
    }

    private function safeFieldErrors(mixed $errors): string
    {
        if (! is_array($errors) || $errors === []) {
            return '';
        }

        $out = [];
        foreach ($errors as $field => $messages) {
            $name = preg_replace('/[^A-Za-z0-9_]/', '', (string) $field) ?? '';
            if ($name === '' || $this->looksSensitiveField($name)) {
                continue;
            }

            $texts = is_array($messages) ? $messages : [$messages];
            $clean = [];
            foreach ($texts as $message) {
                if (! is_scalar($message)) {
                    continue;
                }
                $text = $this->sanitizeProviderText(trim((string) $message));
                if ($text !== '') {
                    $clean[] = $text;
                }
            }
            if ($clean === []) {
                continue;
            }

            $out[] = $name.': '.implode('; ', $clean);
        }

        return implode(' · ', $out);
    }

    private function looksSensitiveField(string $field): bool
    {
        $normalized = strtolower($field);

        return in_array($normalized, ['password', 'token', 'authorization', 'secret', 'api_key', 'apikey'], true);
    }

    private function sanitizeProviderText(string $text): string
    {
        $text = preg_replace('/bearer\s+[A-Za-z0-9._\-]+/i', '[redacted]', $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9_-]{20,}\.[A-Za-z0-9._-]{10,}\b/', '[redacted]', $text) ?? $text;

        return trim($text);
    }

    private function walletBalanceFailureKind(string $message): string
    {
        $normalized = strtolower($message);

        return str_contains($normalized, 'authentication')
            || str_contains($normalized, 'unauthorized')
            || str_contains($normalized, 'invalid credentials')
            ? 'auth'
            : 'provider';
    }

    private function normalizeWalletBalanceAmount(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0) {
                return null;
            }

            return sprintf('%d.00', $value);
        }

        if (is_float($value)) {
            if ($value < 0) {
                return null;
            }

            return number_format($value, 2, '.', '');
        }

        $text = trim((string) $value);
        if ($text === '' || ! is_numeric($text)) {
            return null;
        }

        if ((float) $text < 0) {
            return null;
        }

        return bcadd($text, '0', 2);
    }

    /**
     * @param  list<int|string>  $externalOrderIds
     * @return list<int>
     */
    private function normalizePrintOrderIds(array $externalOrderIds): array
    {
        if ($externalOrderIds === []) {
            throw new ShiprocketNonRetryableException('Shiprocket manifest print requires at least one order id.');
        }

        $normalized = [];
        $seen = [];

        foreach ($externalOrderIds as $externalOrderId) {
            $numeric = $this->strictPositiveOrderId($externalOrderId);
            if (isset($seen[$numeric])) {
                throw new ShiprocketNonRetryableException('Shiprocket manifest print received duplicate order ids.');
            }

            $seen[$numeric] = true;
            $normalized[] = $numeric;
        }

        return $normalized;
    }

    private function strictPositiveOrderId(mixed $externalOrderId): int
    {
        if (is_int($externalOrderId)) {
            if ($externalOrderId <= 0) {
                throw new ShiprocketNonRetryableException('Shiprocket manifest print received an invalid order id.');
            }

            return $externalOrderId;
        }

        if (! is_string($externalOrderId)) {
            throw new ShiprocketNonRetryableException('Shiprocket manifest print received an invalid order id.');
        }

        $trimmed = trim($externalOrderId);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            throw new ShiprocketNonRetryableException('Shiprocket manifest print received an invalid order id.');
        }

        $canonical = ltrim($trimmed, '0');
        if ($canonical === '' || strlen($canonical) > 15) {
            throw new ShiprocketNonRetryableException('Shiprocket manifest print received an invalid order id.');
        }

        return (int) $canonical;
    }

    private function providerNumericId(string $id): int|string
    {
        $trimmed = trim($id);

        return ctype_digit($trimmed) ? (int) $trimmed : $trimmed;
    }

    private function scalar(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function firstArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        if ($value !== [] && array_is_list($value) && is_array($value[0] ?? null)) {
            return $value[0];
        }

        return $value;
    }
}
