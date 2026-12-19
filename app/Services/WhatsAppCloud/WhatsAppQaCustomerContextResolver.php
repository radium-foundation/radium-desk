<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceDocument;
use App\Support\BusinessOrderId;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WhatsAppQaCustomerContextResolver
{
    public const DRIVER_URL = 'https://www.radiumbox.com/download';

    public function __construct(
        private readonly WhatsAppCloudCustomerPhoneMatcher $phoneMatcher,
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ) {}

    /**
     * @return list<string>
     */
    public function phoneVariantsForWaId(string $waId): array
    {
        $last10 = $this->last10Digits($waId);
        if ($last10 === '') {
            return [];
        }

        return $this->phoneMatcher->matchVariants($last10);
    }

  /**
     * @return null|array{
     *     order_id: string,
     *     status: string,
     *     tracking_url: ?string,
     *     tracking_suffix_en: string,
     *     tracking_suffix_hi: string,
     * }
     */
    public function resolveOrderTracking(string $waId, ?string $messageText = null): ?array
    {
        $variants = $this->phoneVariantsForWaId($waId);
        if ($variants === []) {
            return null;
        }

        $mentionedId = $this->extractMentionedOrderId($messageText);
        $commerce = $this->resolveCommerceOrder($variants, $mentionedId);
        $deskOrder = $this->resolveDeskOrder($variants, $mentionedId);

        if ($mentionedId !== null) {
            if ($commerce === null && $deskOrder === null) {
                return null;
            }

            if ($commerce !== null && ! $this->recordPhoneMatches($commerce->customer_phone, $variants)) {
                return null;
            }

            if ($deskOrder !== null && ! $this->recordPhoneMatches($deskOrder->customer_phone, $variants)) {
                return null;
            }
        }

        if ($commerce !== null) {
            return $this->presentCommerceTracking($commerce);
        }

        if ($deskOrder !== null) {
            return $this->presentDeskOrderTracking($deskOrder);
        }

        return null;
    }

    /**
     * @return null|array{
     *     state: string,
     *     order_id: string,
     *     serial_no?: string,
     *     driver_url?: string,
     * }
     */
    public function resolveRdActivation(string $waId, ?string $messageText = null): ?array
    {
        $variants = $this->phoneVariantsForWaId($waId);
        if ($variants === []) {
            return null;
        }

        $mentionedId = $this->extractMentionedOrderId($messageText);
        $order = $this->resolveRdDeskOrder($variants, $mentionedId);

        if ($order === null) {
            return null;
        }

        if ($mentionedId !== null && ! $this->recordPhoneMatches($order->customer_phone, $variants)) {
            return null;
        }

        $orderId = (string) $order->order_id;
        $serial = trim((string) ($order->serial_number ?? ''));

        $activated = $order->completed_at !== null || filled($order->transaction_id);
        if ($activated) {
            return [
                'state' => 'activated',
                'order_id' => $orderId,
                'serial_no' => $serial !== '' ? $serial : 'on file',
                'driver_url' => self::DRIVER_URL,
            ];
        }

        if ($serial === '') {
            return [
                'state' => 'missing_serial',
                'order_id' => $orderId,
            ];
        }

        return [
            'state' => 'in_progress',
            'order_id' => $orderId,
            'serial_no' => $serial,
        ];
    }

    /**
     * @return null|array{
     *     invoice_number: string,
     *     order_id: string,
     *     filename: string,
     *     binary: string,
     *     mime: string,
     * }
     */
    public function resolveInvoicePdf(string $waId, ?string $messageText = null): ?array
    {
        $variants = $this->phoneVariantsForWaId($waId);
        if ($variants === []) {
            return null;
        }

        $mentionedId = $this->extractMentionedOrderId($messageText);

        $phoneScope = $this->expandPhoneScope($variants);

        $query = StatutoryInvoice::query()
            ->with('document')
            ->where('status', StatutoryInvoiceStatus::Issued)
            ->whereIn('buyer_phone', $phoneScope)
            ->orderByDesc('issued_at')
            ->orderByDesc('id');

        if ($mentionedId !== null) {
            $query->where(function ($builder) use ($mentionedId): void {
                $builder->where('source_order_id', $mentionedId)
                    ->orWhere('source_id', $mentionedId)
                    ->orWhere('support_order_id', $mentionedId);
            });
        }

        /** @var StatutoryInvoice|null $invoice */
        $invoice = $query->first();

        if ($invoice === null || ! $this->recordPhoneMatches($invoice->buyer_phone, $variants)) {
            return null;
        }

        $document = $invoice->document;
        if (! $document instanceof StatutoryInvoiceDocument
            || $document->status !== StatutoryInvoiceDocumentStatus::Generated) {
            return null;
        }

        $disk = $document->disk ?: 'local';
        $path = (string) $document->path;
        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $binary = (string) Storage::disk($disk)->get($path);
        if ($binary === '') {
            return null;
        }

        $orderId = (string) ($invoice->source_order_id ?: $invoice->source_id ?: $mentionedId ?: 'your order');
        $invoiceNumber = (string) $invoice->invoice_number;
        $filename = Str::slug($invoiceNumber, '-').'.pdf';
        if ($filename === '.pdf') {
            $filename = 'invoice.pdf';
        }

        return [
            'invoice_number' => $invoiceNumber,
            'order_id' => $orderId,
            'filename' => $filename,
            'binary' => $binary,
            'mime' => (string) ($document->content_type ?: 'application/pdf'),
        ];
    }

    public function extractMentionedOrderId(?string $messageText): ?string
    {
        if ($messageText === null || trim($messageText) === '') {
            return null;
        }

        if (preg_match('/\b(RDS|RBP|RB|RDE|RIN|RDP|RNP|RBX|RD|RN|RS|RC|RA)[0-9A-Z]{2,}\b/i', $messageText, $matches) !== 1) {
            return null;
        }

        $parsed = BusinessOrderId::parse($matches[0]);
        if ($parsed === null) {
            return strtoupper($matches[0]);
        }

        return $parsed['id'];
    }

    /**
     * @param  array<string, string|bool|null>  $tokens
     */
    public function applyTemplateTokens(string $template, array $tokens): ?string
    {
        $reply = $template;
        foreach ($tokens as $key => $value) {
            $reply = str_replace('{{'.$key.'}}', (string) $value, $reply);
        }

        if (preg_match('/\{\{[^}]+\}\}/', $reply) === 1) {
            return null;
        }

        return $reply;
    }

    private function last10Digits(string $phone): string
    {
        $digits = $this->phoneNormalizer->normalizeWaId($phone);
        if (strlen($digits) < 10) {
            return $digits;
        }

        return substr($digits, -10);
    }

    /**
     * @param  list<string>  $variants
     */
    private function recordPhoneMatches(?string $phone, array $variants): bool
    {
        if ($phone === null || trim($phone) === '') {
            return false;
        }

        $recordVariants = $this->phoneMatcher->matchVariants($phone);
        foreach ($recordVariants as $candidate) {
            if (in_array($candidate, $variants, true)) {
                return true;
            }
        }

        $recordLast10 = $this->last10Digits($phone);
        if ($recordLast10 === '') {
            return false;
        }

        foreach ($variants as $variant) {
            if ($this->last10Digits($variant) === $recordLast10) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $variants
     */
    private function resolveCommerceOrder(array $variants, ?string $mentionedId): ?CommerceOrder
    {
        if ($mentionedId !== null) {
            $byId = CommerceOrder::query()
                ->where(function ($query) use ($mentionedId): void {
                    $query->where('source_id', $mentionedId)
                        ->orWhere('order_no', $mentionedId);
                })
                ->orderByDesc('id')
                ->first();

            return $byId instanceof CommerceOrder ? $byId : null;
        }

        return CommerceOrder::query()
            ->whereIn('customer_phone', $this->expandPhoneScope($variants))
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  list<string>  $variants
     */
    private function resolveDeskOrder(array $variants, ?string $mentionedId): ?Order
    {
        if ($mentionedId !== null) {
            $byId = Order::query()->where('order_id', $mentionedId)->first();

            return $byId instanceof Order ? $byId : null;
        }

        return Order::query()
            ->whereIn('customer_phone', $this->expandPhoneScope($variants))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  list<string>  $variants
     */
    private function resolveRdDeskOrder(array $variants, ?string $mentionedId): ?Order
    {
        $base = Order::query()->whereIn('customer_phone', $this->expandPhoneScope($variants));

        if ($mentionedId !== null) {
            $byId = (clone $base)->where('order_id', $mentionedId)->first();

            return $byId instanceof Order ? $byId : null;
        }

        return $base
            ->where(function ($query): void {
                $query->where('order_id', 'like', 'RD%')
                    ->orWhere('order_id', 'like', 'RDS%')
                    ->orWhere('order_id', 'like', 'RB%')
                    ->orWhere('order_id', 'like', 'RN%')
                    ->orWhere('order_id', 'like', 'RS%');
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{
     *     order_id: string,
     *     status: string,
     *     tracking_url: ?string,
     *     tracking_suffix_en: string,
     *     tracking_suffix_hi: string,
     * }
     */
    private function presentCommerceTracking(CommerceOrder $commerce): array
    {
        $orderId = (string) ($commerce->source_id ?: $commerce->order_no);
        $status = $commerce->status->label();

        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()
            ->where('commerce_order_id', $commerce->id)
            ->orderByDesc('id')
            ->first();

        $trackingUrl = null;
        if ($shipment !== null) {
            $explicit = trim((string) ($shipment->tracking_url ?? ''));
            if ($explicit !== '' && str_starts_with(strtolower($explicit), 'https://')) {
                $trackingUrl = $explicit;
            }
            if (filled($shipment->provider_track_status)) {
                $status = (string) $shipment->provider_track_status;
            }
        }

        return $this->trackingPresentation($orderId, $status, $trackingUrl);
    }

    /**
     * @return array{
     *     order_id: string,
     *     status: string,
     *     tracking_url: ?string,
     *     tracking_suffix_en: string,
     *     tracking_suffix_hi: string,
     * }
     */
    private function presentDeskOrderTracking(Order $order): array
    {
        $orderId = (string) $order->order_id;
        $status = filled($order->legacy_order_status)
            ? (string) $order->legacy_order_status
            : (string) ($order->status?->value ?? 'being processed');

        $commerce = CommerceOrder::query()
            ->where(function ($query) use ($order, $orderId): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_id', $orderId);
            })
            ->orderByDesc('id')
            ->first();

        $trackingUrl = null;
        if ($commerce !== null) {
            $presentation = $this->presentCommerceTracking($commerce);

            return $presentation;
        }

        return $this->trackingPresentation($orderId, $status, $trackingUrl);
    }

    /**
     * @return array{
     *     order_id: string,
     *     status: string,
     *     tracking_url: ?string,
     *     tracking_suffix_en: string,
     *     tracking_suffix_hi: string,
     * }
     */
    private function trackingPresentation(string $orderId, string $status, ?string $trackingUrl): array
    {
        $trackingSuffixEn = '';
        $trackingSuffixHi = '';
        if ($trackingUrl !== null && $trackingUrl !== '') {
            $trackingSuffixEn = ' Track here: '.$trackingUrl;
            $trackingSuffixHi = ' ट्रैकिंग लिंक: '.$trackingUrl;
        }

        return [
            'order_id' => $orderId,
            'status' => $status,
            'tracking_url' => $trackingUrl,
            'tracking_suffix_en' => $trackingSuffixEn,
            'tracking_suffix_hi' => $trackingSuffixHi,
        ];
    }

    /**
     * @param  list<string>  $variants
     * @return list<string>
     */
    private function expandPhoneScope(array $variants): array
    {
        $expanded = $variants;
        foreach ($variants as $variant) {
            $last10 = $this->last10Digits($variant);
            if ($last10 === '') {
                continue;
            }
            $expanded[] = $last10;
            $expanded[] = '91'.$last10;
            $expanded[] = '0'.$last10;
        }

        return array_values(array_unique(array_filter($expanded, static fn (string $value): bool => $value !== '')));
    }
}