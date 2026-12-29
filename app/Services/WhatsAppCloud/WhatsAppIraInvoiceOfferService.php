<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceDocument;
use App\Services\StatutoryInvoice\StatutoryInvoiceProviderPdfUrl;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareService;
use App\Support\StorefrontCustomerPortalUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

class WhatsAppIraInvoiceOfferService
{
    public const CACHE_TTL_MINUTES = 30;

    public const MAX_INVOICES = 5;

    /** @var list<string> */
    private const REQUEST_KEYWORDS = ['invoice', 'bill', 'gst', 'receipt'];

    /** @var list<string> */
    private const CONFIRMATIONS = ['yes', 'y', 'haan', 'ha', 'ok', 'send', 'share', 'please send'];

    public function __construct(
        private readonly WhatsAppIraPhoneOwnership $ownership,
        private readonly StatutoryInvoiceShareService $shareService,
        private readonly StatutoryInvoiceProviderPdfUrl $providerPdfUrl,
    ) {}

    public function cacheKey(string $waId): string
    {
        return 'wa:ira:invoice_offer:'.$waId;
    }

    public function isInvoiceRequest(string $normalizedBody): bool
    {
        foreach (self::REQUEST_KEYWORDS as $keyword) {
            if (preg_match('/\b'.preg_quote($keyword, '/').'\b/u', $normalizedBody) === 1) {
                return true;
            }
        }

        return false;
    }

    public function isShortConfirmation(string $normalizedBody): bool
    {
        return in_array($normalizedBody, self::CONFIRMATIONS, true);
    }

    public function hasActiveOffer(string $waId): bool
    {
        return Cache::has($this->cacheKey($waId));
    }

    /**
     * @return null|array{reply: string}
     */
    public function offerForSender(string $waId): ?array
    {
        $invoices = $this->verifiedInvoicesForSender($waId);
        if ($invoices === []) {
            return null;
        }

        $ids = array_map(static fn (StatutoryInvoice $invoice): int => (int) $invoice->id, $invoices);
        Cache::put($this->cacheKey($waId), [
            'statutory_invoice_ids' => $ids,
        ], now()->addMinutes(self::CACHE_TTL_MINUTES));

        $channel = $invoices[0]->channel instanceof StatutoryInvoiceChannel
            ? $invoices[0]->channel
            : StatutoryInvoiceChannel::tryFrom((string) $invoices[0]->channel);
        $url = StorefrontCustomerPortalUrl::loginUrl($channel);
        $count = count($invoices);

        $reply = $count === 1
            ? 'You can log in and download your GST invoice anytime here: '.$url.'. Reply **YES** if you\'d like me to share the PDF right here on WhatsApp.'
            : 'You have '.$count.' recent GST invoices. You can log in and download all of them anytime here: '.$url.'. Reply **YES** if you\'d like me to send all '.$count.' PDFs right here on WhatsApp.';

        return ['reply' => $reply];
    }

    /**
     * @return null|array{
     *     reply: string,
     *     documents: list<array{binary: string, filename: string, mime: string, caption: string}>
     * }
     */
    public function consumeOfferAndBuildDocuments(string $waId): ?array
    {
        $payload = Cache::pull($this->cacheKey($waId));
        if (! is_array($payload)) {
            return null;
        }

        $ids = $payload['statutory_invoice_ids'] ?? [];
        if (! is_array($ids) || $ids === []) {
            return null;
        }

        $documents = [];
        foreach ($ids as $id) {
            $invoice = StatutoryInvoice::query()->find((int) $id);
            if (! $invoice instanceof StatutoryInvoice) {
                continue;
            }
            if (! $this->invoiceStillOwnedBySender($waId, $invoice)) {
                continue;
            }

            $document = $this->documentPayload($invoice);
            if ($document !== null) {
                $documents[] = $document;
            }
        }

        if ($documents === []) {
            return null;
        }

        $count = count($documents);
        $reply = $count === 1
            ? 'Sharing your GST invoice PDF here.'
            : 'Sharing all '.$count.' GST invoice PDFs here.';

        return [
            'reply' => $reply,
            'documents' => $documents,
        ];
    }

    /**
     * @return list<StatutoryInvoice>
     */
    public function verifiedInvoicesForSender(string $waId): array
    {
        $variants = $this->ownership->ownedPhoneVariants($waId);
        if ($variants === []) {
            return [];
        }

        $phoneScope = $this->ownership->expandPhoneScope($variants);

        $invoices = StatutoryInvoice::query()
            ->with('document')
            ->where('status', StatutoryInvoiceStatus::Issued)
            ->whereIn('buyer_phone', $phoneScope)
            ->where('issued_at', '>=', now()->subDays(90))
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->limit(self::MAX_INVOICES)
            ->get();

        $verified = [];
        foreach ($invoices as $invoice) {
            if (! $this->ownership->phoneMatches((string) ($invoice->buyer_phone ?? ''), $variants)) {
                continue;
            }
            if (! $this->hasGeneratedPdf($invoice)) {
                continue;
            }
            $verified[] = $invoice;
        }

        return $verified;
    }

    private function invoiceStillOwnedBySender(string $waId, StatutoryInvoice $invoice): bool
    {
        $variants = $this->ownership->ownedPhoneVariants($waId);

        return $this->ownership->phoneMatches((string) ($invoice->buyer_phone ?? ''), $variants);
    }

    private function hasGeneratedPdf(StatutoryInvoice $invoice): bool
    {
        $document = $invoice->document;

        return $document instanceof StatutoryInvoiceDocument
            && $document->status === StatutoryInvoiceDocumentStatus::Generated
            && filled($document->path);
    }

    /**
     * @return null|array{binary: string, filename: string, mime: string, caption: string}
     */
    private function documentPayload(StatutoryInvoice $invoice): ?array
    {
        $binary = $this->pdfBinary($invoice);
        if ($binary === '') {
            return null;
        }

        try {
            $filename = $this->providerPdfUrl->fileName($invoice);
        } catch (Throwable) {
            $filename = trim((string) $invoice->invoice_number).'.pdf';
            if ($filename === '.pdf') {
                $filename = 'invoice.pdf';
            }
        }

        return [
            'binary' => $binary,
            'filename' => $filename,
            'mime' => 'application/pdf',
            'caption' => (string) $invoice->invoice_number,
        ];
    }

    private function pdfBinary(StatutoryInvoice $invoice): string
    {
        try {
            $url = $this->providerPdfUrl->temporaryUrl($invoice);
            $response = Http::timeout(15)->get($url);
            if ($response->successful() && $response->body() !== '') {
                return $response->body();
            }
        } catch (Throwable) {
            // Fall back to the stored PDF when a provider URL cannot be fetched.
        }

        try {
            return $this->shareService->pdfBinary($invoice);
        } catch (Throwable) {
            $invoice->loadMissing('document');
            $document = $invoice->document;
            if (! $document instanceof StatutoryInvoiceDocument) {
                return '';
            }
            $disk = $document->disk ?: 'local';
            $path = (string) $document->path;
            if ($path === '' || ! Storage::disk($disk)->exists($path)) {
                return '';
            }

            return (string) Storage::disk($disk)->get($path);
        }
    }
}
