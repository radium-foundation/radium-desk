<?php

namespace App\Services\Customer360;

use App\Enums\ShiprocketTrackNormalized;
use App\Mail\ProductReviewRequestMail;
use App\Models\AuditLog;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Notifications\NotificationCustomerContactResolver;
use App\Services\Notifications\NotificationMailSender;
use App\Services\RadiumBox\RadiumBoxReviewLinkClient;
use App\Services\ShortLinks\ShortLinkService;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class Customer360ProductReviewService
{
    public function __construct(
        private readonly RadiumBoxReviewLinkClient $client,
        private readonly ProductReviewLinkAllowlist $allowlist,
        private readonly ProductReviewRequestAuditTrail $auditTrail,
        private readonly NotificationCustomerContactResolver $contacts,
        private readonly NotificationMailSender $mailSender,
        private readonly ProductReviewStorefrontFallback $storefrontFallback,
        private readonly GoogleBusinessReviewLocator $googleLocator,
        private readonly ShortLinkService $shortLinks,
        private readonly WhatsAppCloudClient $whatsAppCloud,
        private readonly WhatsAppCloudInboxService $whatsAppInbox,
    ) {}

    public function authorizedOrder(User $user, string $orderCode): Order
    {
        if (! $user->can('viewAny', Incident::class)) {
            throw new AuthorizationException('You are not allowed to view Customer 360.');
        }

        $normalized = strtoupper(trim($orderCode));
        if (preg_match('/\A(RBP|RDE|RDP)[A-Z0-9\-]*\z/', $normalized) !== 1) {
            abort(404, 'Order not found');
        }

        $order = Order::query()
            ->whereRaw('upper(order_id) = ?', [$normalized])
            ->first();

        if ($order === null) {
            abort(404, 'Order not found');
        }

        return $order;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function links(Order $order): array
    {
        $fetched = $this->client->fetch((string) $order->order_id);
        $useFallback = $this->shouldUseStorefrontFallback($order, $fetched);

        if (! $useFallback && $fetched['status'] === 'not_found') {
            return [
                'status' => 404,
                'body' => ['message' => 'Order not found'],
            ];
        }

        if (! $useFallback && $fetched['status'] !== 'ok') {
            return [
                'status' => 503,
                'body' => ['message' => $fetched['message'] ?? 'Review links are temporarily unavailable.'],
            ];
        }

        $sent = $this->latestSends($order);
        $phone = $this->whatsappDigits($order->customer_phone);
        $products = [];
        $sourceProducts = $useFallback ? $this->storefrontFallback->products($order) : $fetched['products'];

        foreach ($sourceProducts as $product) {
            $stamp = $sent['product:'.$product['product_id']] ?? null;
            $reviewUrl = $product['signed_review_url'] !== null
                ? $this->shortLinks->shorten((string) $product['signed_review_url'], source: 'customer360_review')
                : null;
            $message = $reviewUrl !== null
                ? ProductReviewRequestMessage::forProduct($product['product_name'], (string) $order->order_id, $reviewUrl)
                : null;

            $products[] = [
                'product_id' => $product['product_id'],
                'product_name' => $product['product_name'],
                'signed_review_url' => $reviewUrl,
                'review_submitted' => $product['review_submitted'],
                'rating' => $product['rating'],
                'message' => $message,
                'sent_at' => $stamp?->timezone('Asia/Kolkata')->toIso8601String(),
                'sent_label' => $this->auditTrail->sentLabel($stamp),
            ];
        }

        $google = $this->googleBusiness($order, $sent['google'] ?? null, $phone);

        return [
            'status' => 200,
            'body' => [
                'order_code' => (string) $order->order_id,
                'delivered' => $this->shipmentDelivered($order),
                'can_email' => $this->contacts->resolveEmail($order) !== null && $this->mailSender->isEnabled(),
                'has_whatsapp' => $phone !== null,
                'products' => $products,
                'google_business' => $google,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function send(Order $order, User $actor, array $input): array
    {
        $channel = (string) ($input['channel'] ?? '');
        $target = (string) ($input['target'] ?? 'product');
        $delivered = $this->shipmentDelivered($order);

        if (! $delivered && ! ($input['confirm_undelivered'] ?? false)) {
            return [
                'status' => 409,
                'body' => [
                    'success' => false,
                    'needs_confirmation' => true,
                    'message' => 'Shipment not marked Delivered yet — send anyway?',
                ],
            ];
        }

        if ($target === 'google') {
            return $this->sendGoogle($order, $actor, $channel, isset($input['google_branch']) ? (string) $input['google_branch'] : null);
        }

        $productId = trim((string) ($input['product_id'] ?? ''));
        $submittedUrl = trim((string) ($input['signed_review_url'] ?? ''));
        $resolvedSubmittedUrl = $this->shortLinks->resolvePublicUrl($submittedUrl) ?? $submittedUrl;

        if ($productId === '' || ! $this->allowlist->allows($resolvedSubmittedUrl)) {
            throw ValidationException::withMessages([
                'signed_review_url' => 'The review link must be a RadiumBox product review URL.',
            ]);
        }

        $fetched = $this->client->fetch((string) $order->order_id);
        $useFallback = $this->shouldUseStorefrontFallback($order, $fetched);

        if (! $useFallback && $fetched['status'] === 'not_found') {
            return [
                'status' => 404,
                'body' => ['message' => 'Order not found'],
            ];
        }

        if (! $useFallback && $fetched['status'] !== 'ok') {
            return [
                'status' => 503,
                'body' => ['message' => $fetched['message'] ?? 'Review links are temporarily unavailable.'],
            ];
        }

        $candidates = $useFallback ? $this->storefrontFallback->products($order) : $fetched['products'];
        $product = null;
        foreach ($candidates as $candidate) {
            if ($candidate['product_id'] !== $productId) {
                continue;
            }

            $freshUrl = $candidate['signed_review_url'];
            if (
                $freshUrl !== null
                && $this->allowlist->allows($freshUrl)
                && $this->signedReviewUrlsReferToSameLink($resolvedSubmittedUrl, $freshUrl)
            ) {
                $product = $candidate;
            }

            break;
        }

        if ($product === null) {
            throw ValidationException::withMessages([
                'signed_review_url' => 'The review link does not match this order.',
            ]);
        }

        if ($product['review_submitted']) {
            throw ValidationException::withMessages([
                'product_id' => 'This product already has a review.',
            ]);
        }

        $freshSignedReviewUrl = $this->shortLinks->shorten(
            (string) $product['signed_review_url'],
            source: 'customer360_review',
        );
        $message = ProductReviewRequestMessage::forProduct($product['product_name'], (string) $order->order_id, $freshSignedReviewUrl);
        if (! ProductReviewRequestMessage::isPolicySafe($message)) {
            throw ValidationException::withMessages([
                'message' => 'This review request cannot be sent.',
            ]);
        }

        return $this->dispatch(
            order: $order,
            actor: $actor,
            channel: $channel,
            target: 'product',
            productId: $product['product_id'],
            productName: $product['product_name'],
            message: $message,
            reviewUrl: $freshSignedReviewUrl,
        );
    }

    private function signedReviewUrlsReferToSameLink(string $submittedUrl, string $freshUrl): bool
    {
        $submittedParts = parse_url($submittedUrl);
        $freshParts = parse_url($freshUrl);

        if (! is_array($submittedParts) || ! is_array($freshParts)) {
            return false;
        }

        $submittedScheme = strtolower((string) ($submittedParts['scheme'] ?? ''));
        $freshScheme = strtolower((string) ($freshParts['scheme'] ?? ''));
        $submittedHost = strtolower((string) ($submittedParts['host'] ?? ''));
        $freshHost = strtolower((string) ($freshParts['host'] ?? ''));

        if ($submittedScheme === '' || $freshScheme === '' || $submittedHost === '' || $freshHost === '') {
            return false;
        }

        if ($submittedScheme !== $freshScheme || $submittedHost !== $freshHost) {
            return false;
        }

        return ($submittedParts['path'] ?? '') === ($freshParts['path'] ?? '');
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function sendGoogle(Order $order, User $actor, string $channel, ?string $googleBranch = null): array
    {
        if ($channel === 'email') {
            throw ValidationException::withMessages([
                'channel' => 'Google review requests can be copied or opened on WhatsApp.',
            ]);
        }

        $resolved = $this->googleLocator->resolve($order, $googleBranch);
        $url = $resolved['url'] ?? $this->configuredGoogleUrl();
        if ($url === null) {
            throw ValidationException::withMessages([
                'target' => 'A Google review link is not configured.',
            ]);
        }

        $message = ProductReviewRequestMessage::forGoogle($url);
        if (! ProductReviewRequestMessage::isPolicySafe($message)) {
            throw ValidationException::withMessages([
                'message' => 'This review request cannot be sent.',
            ]);
        }

        return $this->dispatch(
            order: $order,
            actor: $actor,
            channel: $channel,
            target: 'google',
            productId: null,
            productName: 'Google review',
            message: $message,
            reviewUrl: $url,
        );
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function dispatch(
        Order $order,
        User $actor,
        string $channel,
        string $target,
        ?string $productId,
        ?string $productName,
        string $message,
        string $reviewUrl,
    ): array {
        $email = $this->contacts->resolveEmail($order);
        $phone = $this->whatsappDigits($order->customer_phone);
        $whatsappUrl = null;
        $deliveryMode = null;

        if ($channel === 'email') {
            if ($email === null) {
                throw ValidationException::withMessages([
                    'email' => 'Customer email address is not available.',
                ]);
            }

            if (! $this->mailSender->isEnabled()) {
                throw ValidationException::withMessages([
                    'email' => 'Email delivery is disabled.',
                ]);
            }

            $result = $this->mailSender->send(
                $email,
                new ProductReviewRequestMail(
                    customerName: trim((string) ($order->customer_name ?: 'Customer')),
                    productName: $productName ?: 'your product',
                    orderCode: (string) $order->order_id,
                    reviewUrl: $reviewUrl,
                ),
            );

            if (! $result['success']) {
                Log::warning('review_request.email.failed', [
                    'order_id' => $order->id,
                    'actor_id' => $actor->id,
                ]);

                throw ValidationException::withMessages([
                    'email' => 'The review request email could not be sent.',
                ]);
            }
        }

        if ($channel === 'whatsapp') {
            if ($phone === null) {
                throw ValidationException::withMessages([
                    'whatsapp' => 'Customer phone number is not available.',
                ]);
            }

            $delivery = $this->deliverWhatsApp(
                order: $order,
                actor: $actor,
                target: $target,
                productName: $productName,
                phone: $phone,
                message: $message,
                reviewUrl: $reviewUrl,
            );
            $whatsappUrl = $delivery['whatsapp_url'];
            $deliveryMode = $delivery['delivery_mode'];
        }

        $incident = $order->incidents()->latest('id')->first();
        $audit = $this->auditTrail->record(
            order: $order,
            incident: $incident,
            actor: $actor,
            channel: $channel,
            target: $target,
            productId: $productId,
            productName: $productName,
            recipient: ProductReviewRequestAuditTrail::maskRecipient($email, $order->customer_phone, $channel),
        );

        $sentAt = $audit?->created_at ?? now();

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'channel' => $channel,
                'sent_at' => $sentAt->timezone('Asia/Kolkata')->toIso8601String(),
                'sent_label' => $this->auditTrail->sentLabel($sentAt),
                'message' => $message,
                'whatsapp_url' => $whatsappUrl,
                'delivery_mode' => $deliveryMode,
            ],
        ];
    }

    /**
     * @return array{whatsapp_url: ?string, delivery_mode: ?string}
     */
    private function deliverWhatsApp(
        Order $order,
        User $actor,
        string $target,
        ?string $productName,
        string $phone,
        string $message,
        string $reviewUrl,
    ): array {
        $waMe = [
            'whatsapp_url' => 'https://wa.me/'.$phone.'?text='.rawurlencode($message),
            'delivery_mode' => null,
        ];

        if ($target !== 'product' || ! $this->whatsAppCloudConfigured()) {
            return $waMe;
        }

        $shortCode = $this->shortLinkPathCode($reviewUrl);

        try {
            if ($this->whatsAppInbox->customerPhoneWithin24HourServiceWindow($phone)) {
                try {
                    $this->whatsAppCloud->sendText($phone, $message, sentByUserId: $actor->id);

                    return [
                        'whatsapp_url' => null,
                        'delivery_mode' => 'direct_text',
                    ];
                } catch (Throwable $exception) {
                    if (! WhatsAppCloudClient::isOutsideServiceWindowError($exception)) {
                        throw $exception;
                    }

                    Log::info('review_request.whatsapp.direct_text_outside_window', [
                        'order_id' => $order->id,
                        'actor_id' => $actor->id,
                    ]);
                }
            }

            if ($shortCode === null) {
                return $waMe;
            }

            $customerName = trim((string) $order->customer_name);
            $this->whatsAppCloud->sendTemplate(
                $phone,
                (string) config('whatsapp_cloud.product_review_request_template_name', 'radium_product_review_request'),
                (string) config('whatsapp_cloud.product_review_request_template_language', 'en'),
                [
                    $customerName !== '' ? $customerName : 'Customer',
                    (string) $order->order_id,
                    filled($productName) ? (string) $productName : 'your product',
                ],
                urlButtonParameters: [$shortCode],
                sentByUserId: $actor->id,
            );

            return [
                'whatsapp_url' => null,
                'delivery_mode' => 'whatsapp_template',
            ];
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('review_request.whatsapp.failed', [
                'order_id' => $order->id,
                'actor_id' => $actor->id,
                'error' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'whatsapp' => 'The review request could not be sent on WhatsApp.',
            ]);
        }
    }

    private function whatsAppCloudConfigured(): bool
    {
        return config('whatsapp_cloud.enabled') === true
            && filled(config('whatsapp_cloud.phone_number_id'))
            && filled(config('whatsapp_cloud.access_token'));
    }

    private function shortLinkPathCode(string $reviewUrl): ?string
    {
        $parts = parse_url($reviewUrl);
        if (! is_array($parts)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ! $this->shortLinks->hostIsShortDomain($host)) {
            return null;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');
        if ($path === '' || str_contains($path, '/')) {
            return null;
        }

        return $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function googleBusiness(Order $order, ?CarbonInterface $sentAt, ?string $phone): ?array
    {
        $resolved = $this->googleLocator->resolve($order);
        $url = $resolved['url'] ?? $this->configuredGoogleUrl();
        if ($url === null) {
            return null;
        }

        $message = ProductReviewRequestMessage::forGoogle($url);

        return [
            'url' => $url,
            'message' => $message,
            'recommended_branch' => $resolved['branch'] ?? GoogleBusinessReviewLocator::BRANCH_MUMBAI,
            'mumbai_url' => $resolved['mumbai_url'] ?? $url,
            'delhi_url' => $resolved['delhi_url'] ?? $url,
            'mumbai_message' => ProductReviewRequestMessage::forGoogle($resolved['mumbai_url'] ?? $url),
            'delhi_message' => ProductReviewRequestMessage::forGoogle($resolved['delhi_url'] ?? $url),
            'sent_at' => $sentAt?->timezone('Asia/Kolkata')->toIso8601String(),
            'sent_label' => $this->auditTrail->sentLabel($sentAt),
            'whatsapp_url' => $phone !== null
                ? 'https://wa.me/'.$phone.'?text='.rawurlencode($message)
                : null,
        ];
    }

    /**
     * @param  array{status: string, products?: list<array<string, mixed>>}  $fetched
     */
    private function shouldUseStorefrontFallback(Order $order, array $fetched): bool
    {
        if (! $this->storefrontFallback->applies($order)) {
            return false;
        }

        if (($fetched['status'] ?? '') === 'not_found') {
            return true;
        }

        if (($fetched['status'] ?? '') !== 'ok') {
            return false;
        }

        return ! $this->hasSignedReviewUrl(is_array($fetched['products'] ?? null) ? $fetched['products'] : []);
    }

    /**
     * @param  list<array<string, mixed>>  $products
     */
    private function hasSignedReviewUrl(array $products): bool
    {
        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }
            if (filled($product['signed_review_url'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function configuredGoogleUrl(): ?string
    {
        $url = trim((string) config('services.reviews.google_business_url', ''));
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }

        if (! filled($parts['host'] ?? null) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    private function shipmentDelivered(Order $order): bool
    {
        $fulfilmentIds = HardwareFulfilment::query()
            ->where('source_id', $order->order_id)
            ->pluck('id');

        if ($fulfilmentIds->isEmpty()) {
            return false;
        }

        $normalized = Shipment::query()
            ->whereIn('hardware_fulfilment_id', $fulfilmentIds)
            ->orderByDesc('id')
            ->value('provider_track_normalized');

        return strtolower(trim((string) $normalized)) === ShiprocketTrackNormalized::Delivered->value;
    }

    /**
     * @return array<string, CarbonInterface>
     */
    private function latestSends(Order $order): array
    {
        $incidentIds = $order->incidents()->pluck('id');

        $logs = AuditLog::query()
            ->whereIn('event', [
                ProductReviewRequestAuditTrail::EVENT_SENT,
                ProductReviewRequestAuditTrail::EVENT_COPIED,
            ])
            ->where(function ($query) use ($order, $incidentIds): void {
                $query->where(function ($orderQuery) use ($order): void {
                    $orderQuery
                        ->where('auditable_type', $order->getMorphClass())
                        ->where('auditable_id', $order->getKey());
                });

                if ($incidentIds->isNotEmpty()) {
                    $query->orWhere(function ($incidentQuery) use ($incidentIds): void {
                        $incidentQuery
                            ->where('auditable_type', (new Incident)->getMorphClass())
                            ->whereIn('auditable_id', $incidentIds);
                    });
                }
            })
            ->orderByDesc('id')
            ->get(['created_at', 'new_values']);

        $stamps = [];

        foreach ($logs as $log) {
            if (! $log->created_at instanceof CarbonInterface) {
                continue;
            }

            $values = is_array($log->new_values) ? $log->new_values : [];
            $key = ($values['target'] ?? 'product') === 'google'
                ? 'google'
                : 'product:'.trim((string) ($values['product_id'] ?? ''));

            if ($key === 'product:' || isset($stamps[$key])) {
                continue;
            }

            $stamps[$key] = $log->created_at;
        }

        return $stamps;
    }

    private function whatsappDigits(mixed $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        if (strlen($digits) === 10) {
            $digits = '91'.$digits;
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return $digits;
    }
}
