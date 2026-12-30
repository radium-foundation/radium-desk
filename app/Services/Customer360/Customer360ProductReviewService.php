<?php

namespace App\Services\Customer360;

use App\Enums\ShiprocketTrackNormalized;
use App\Mail\GoogleReviewRequestMail;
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
    public const GOOGLE_WHATSAPP_OUTSIDE_WINDOW = 'Outside 24-hour WhatsApp window for Google Review — please send via Email instead.';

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
            $freshUrl = is_string($product['signed_review_url'] ?? null) ? (string) $product['signed_review_url'] : '';

            $products[] = [
                'product_id' => $product['product_id'],
                'product_name' => $product['product_name'],
                'has_review_link' => $freshUrl !== '' && $this->allowlist->allows($freshUrl),
                'review_submitted' => $product['review_submitted'],
                'rating' => $product['rating'],
                'sent_at' => $stamp?->timezone('Asia/Kolkata')->toIso8601String(),
                'sent_label' => $this->auditTrail->sentLabel($stamp),
            ];
        }

        $google = $this->googleBusiness($order, $sent['google'] ?? null);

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
        if ($productId === '') {
            throw ValidationException::withMessages([
                'product_id' => 'A product is required to send this review request.',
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
            if (($candidate['product_id'] ?? null) === $productId) {
                $product = $candidate;
                break;
            }
        }

        $freshUrl = is_array($product) && is_string($product['signed_review_url'] ?? null)
            ? (string) $product['signed_review_url']
            : '';

        if ($product === null || $freshUrl === '' || ! $this->allowlist->allows($freshUrl)) {
            throw ValidationException::withMessages([
                'product_id' => 'The review link does not match this order.',
            ]);
        }

        if ($product['review_submitted']) {
            throw ValidationException::withMessages([
                'product_id' => 'This product already has a review.',
            ]);
        }

        $freshSignedReviewUrl = $this->shortLinks->shorten(
            $freshUrl,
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

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function sendGoogle(Order $order, User $actor, string $channel, ?string $googleBranch = null): array
    {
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

        $branch = ($resolved['branch'] ?? GoogleBusinessReviewLocator::BRANCH_MUMBAI) === GoogleBusinessReviewLocator::BRANCH_DELHI
            ? GoogleBusinessReviewLocator::BRANCH_DELHI
            : GoogleBusinessReviewLocator::BRANCH_MUMBAI;

        return $this->dispatch(
            order: $order,
            actor: $actor,
            channel: $channel,
            target: 'google',
            productId: null,
            productName: 'Google review',
            message: $message,
            reviewUrl: $url,
            googleBranch: $branch,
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
        ?string $googleBranch = null,
    ): array {
        $email = $this->contacts->resolveEmail($order);
        $phone = $this->whatsappDigits($order->customer_phone);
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

            $mail = $target === 'google'
                ? new GoogleReviewRequestMail(
                    customerName: trim((string) ($order->customer_name ?: 'Customer')),
                    branchLabel: $googleBranch === GoogleBusinessReviewLocator::BRANCH_DELHI ? 'Delhi' : 'Mumbai',
                    reviewUrl: $reviewUrl,
                )
                : new ProductReviewRequestMail(
                    customerName: trim((string) ($order->customer_name ?: 'Customer')),
                    productName: $productName ?: 'your product',
                    orderCode: (string) $order->order_id,
                    reviewUrl: $reviewUrl,
                );

            $result = $this->mailSender->send($email, $mail);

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

            $deliveryMode = $this->deliverWhatsApp(
                order: $order,
                actor: $actor,
                target: $target,
                productName: $productName,
                phone: $phone,
                message: $message,
                reviewUrl: $reviewUrl,
            );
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
                'delivery_mode' => $deliveryMode,
                'sent_at' => $sentAt->timezone('Asia/Kolkata')->toIso8601String(),
                'sent_label' => $this->auditTrail->sentLabel($sentAt),
            ],
        ];
    }

    private function deliverWhatsApp(
        Order $order,
        User $actor,
        string $target,
        ?string $productName,
        string $phone,
        string $message,
        string $reviewUrl,
    ): string {
        if (! $this->whatsAppCloudConfigured()) {
            throw ValidationException::withMessages([
                'whatsapp' => 'WhatsApp Cloud is required to send this review request.',
            ]);
        }

        try {
            if ($target === 'google') {
                return $this->deliverGoogleWhatsApp($order, $actor, $phone, $message);
            }

            $shortCode = $this->shortLinkPathCode($reviewUrl);
            if ($shortCode === null) {
                throw ValidationException::withMessages([
                    'whatsapp' => 'The review request could not be sent on WhatsApp.',
                ]);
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

            return 'whatsapp_template';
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

    private function deliverGoogleWhatsApp(Order $order, User $actor, string $phone, string $message): string
    {
        if (! $this->whatsAppInbox->customerPhoneWithin24HourServiceWindow($phone)) {
            throw ValidationException::withMessages([
                'whatsapp' => self::GOOGLE_WHATSAPP_OUTSIDE_WINDOW,
            ]);
        }

        try {
            $this->whatsAppCloud->sendText($phone, $message, sentByUserId: $actor->id);
        } catch (Throwable $exception) {
            if (WhatsAppCloudClient::isOutsideServiceWindowError($exception)) {
                throw ValidationException::withMessages([
                    'whatsapp' => self::GOOGLE_WHATSAPP_OUTSIDE_WINDOW,
                ]);
            }

            throw $exception;
        }

        return 'direct_text';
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
    private function googleBusiness(Order $order, ?CarbonInterface $sentAt): ?array
    {
        $resolved = $this->googleLocator->resolve($order);
        $url = $resolved['url'] ?? $this->configuredGoogleUrl();
        if ($url === null) {
            return null;
        }

        return [
            'recommended_branch' => $resolved['branch'] ?? GoogleBusinessReviewLocator::BRANCH_MUMBAI,
            'sent_at' => $sentAt?->timezone('Asia/Kolkata')->toIso8601String(),
            'sent_label' => $this->auditTrail->sentLabel($sentAt),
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
            ->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)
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
