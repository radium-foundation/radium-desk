<?php

namespace App\Services\Purchasing;

use App\Models\PurchasingDocument;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Storage\CloudflareR2Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchasingDocumentService
{
    public function __construct(
        private readonly PurchasingAuditService $audit,
        private readonly CloudflareR2Client $r2,
    ) {}

    public function buildSupplierInvoiceFilename(SupplierInvoice $invoice, ?string $originalFilename = null): string
    {
        $invoice->loadMissing(['purchaseOrder', 'vendor']);

        $extension = 'pdf';
        if (filled($originalFilename)) {
            $parsedExtension = pathinfo($originalFilename, PATHINFO_EXTENSION);
            if (is_string($parsedExtension) && $parsedExtension !== '') {
                $extension = strtolower($parsedExtension);
            }
        }

        $segments = array_filter([
            $this->sanitizeFilenameSegment((string) ($invoice->purchaseOrder?->po_number ?? '')),
            $this->vendorShortSegment((string) ($invoice->vendor?->business_name ?? '')),
            $this->sanitizeInvoiceNumberSegment((string) ($invoice->supplier_invoice_number ?? '')),
            $invoice->invoice_date?->format('Y-m-d') ?? '',
        ], fn (string $segment): bool => $segment !== '');

        $base = $segments !== [] ? implode('_', $segments) : 'supplier-invoice';
        $base = $this->collapseDuplicateSeparators($this->stripUnsafeFilesystemCharacters($base));

        return $base.'.'.$extension;
    }

    public function attachSupplierInvoice(SupplierInvoice $invoice, UploadedFile $file, User $actor): PurchasingDocument
    {
        $storedFilename = $this->buildSupplierInvoiceFilename($invoice, $file->getClientOriginalName());

        return DB::transaction(function () use ($invoice, $file, $actor, $storedFilename): PurchasingDocument {
            if ($this->r2->isConfigured()) {
                $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
                $key = sprintf(
                    'purchasing/supplier-invoices/%s/%s/inv-%d-%s.%s',
                    now()->format('Y'),
                    now()->format('m'),
                    $invoice->id,
                    (string) Str::uuid(),
                    $ext,
                );

                $bytes = file_get_contents($file->getRealPath());
                if ($bytes === false) {
                    throw ValidationException::withMessages([
                        'document' => 'The supplier invoice document could not be stored.',
                    ]);
                }

                $contentType = $file->getMimeType() ?: 'application/octet-stream';
                $this->r2->putObject($key, $bytes, $contentType);

                $document = PurchasingDocument::query()->create([
                    'document_type' => 'supplier_invoice',
                    'related_type' => SupplierInvoice::class,
                    'related_id' => $invoice->id,
                    'disk' => 'r2',
                    'path' => $key,
                    'original_filename' => $storedFilename,
                    'mime_type' => $file->getClientMimeType(),
                    'size_bytes' => $file->getSize() ?: null,
                    'uploaded_by_user_id' => $actor->id,
                    'uploaded_at' => now(),
                ]);
            } else {
                $directory = 'private/purchasing/supplier-invoices/'.$invoice->id;
                $stored = $file->store($directory, 'local');

                if (! is_string($stored) || $stored === '') {
                    throw ValidationException::withMessages([
                        'document' => 'The supplier invoice document could not be stored.',
                    ]);
                }

                $document = PurchasingDocument::query()->create([
                    'document_type' => 'supplier_invoice',
                    'related_type' => SupplierInvoice::class,
                    'related_id' => $invoice->id,
                    'disk' => 'local',
                    'path' => $stored,
                    'original_filename' => $storedFilename,
                    'mime_type' => $file->getClientMimeType(),
                    'size_bytes' => $file->getSize() ?: null,
                    'uploaded_by_user_id' => $actor->id,
                    'uploaded_at' => now(),
                ]);
            }

            $this->audit->log($actor, 'supplier_invoice.document_uploaded', $invoice, null, [
                'document_id' => $document->id,
                'filename' => $document->original_filename,
            ]);

            return $document;
        });
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|StreamedResponse
     */
    public function downloadResponse(PurchasingDocument $document, ?string $downloadFilename = null)
    {
        $filename = $this->asciiSafeDownloadFilename($downloadFilename ?: $document->original_filename ?: 'document');
        $mimeType = $document->mime_type ?? 'application/octet-stream';
        $isPdf = $mimeType === 'application/pdf' || str_ends_with(strtolower($filename), '.pdf');
        $dispositionType = $isPdf ? 'inline' : 'attachment';
        $contentDisposition = sprintf('%s; filename="%s"', $dispositionType, $filename);

        if ($document->disk === 'r2') {
            abort_unless($this->r2->isConfigured(), 404);

            return redirect()->away($this->r2->presignedGetUrl($document->path, 600, $contentDisposition));
        }

        abort_unless(Storage::disk($document->disk)->exists($document->path), 404);

        return Storage::disk($document->disk)->response(
            $document->path,
            $filename,
            [
                'Content-Type' => $mimeType,
                'Content-Disposition' => $contentDisposition,
            ],
        );
    }

    private function vendorShortSegment(string $businessName): string
    {
        $normalized = trim($businessName);
        if ($normalized === '') {
            return 'Vendor';
        }

        $withoutSuffixes = preg_replace(
            '/\b(pvt|ltd|private|limited|india|llp|inc)\b\.?/iu',
            '',
            $normalized,
        ) ?? $normalized;
        $withoutPunctuation = preg_replace('/[(),.]+/', ' ', $withoutSuffixes) ?? $withoutSuffixes;
        $words = preg_split('/\s+/u', trim($withoutPunctuation), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_slice($words, 0, 3);

        $short = implode('-', $words);
        $short = $this->collapseDuplicateSeparators($this->stripUnsafeFilesystemCharacters($short));

        if ($short === '') {
            return 'Vendor';
        }

        if (strlen($short) > 24) {
            $short = rtrim(substr($short, 0, 24), '-');
        }

        return $short !== '' ? $short : 'Vendor';
    }

    private function sanitizeFilenameSegment(string $value): string
    {
        $segment = trim($value);
        if ($segment === '') {
            return '';
        }

        return $this->collapseDuplicateSeparators($this->stripUnsafeFilesystemCharacters($segment));
    }

    private function sanitizeInvoiceNumberSegment(string $invoiceNumber): string
    {
        $segment = trim($invoiceNumber);
        if ($segment === '') {
            return '';
        }

        $segment = preg_replace('/[\/\s]+/', '-', $segment) ?? $segment;

        return $this->collapseDuplicateSeparators($this->stripUnsafeFilesystemCharacters($segment));
    }

    private function stripUnsafeFilesystemCharacters(string $value): string
    {
        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '-', $value) ?? $value;

        return trim($cleaned, '-_.');
    }

    private function collapseDuplicateSeparators(string $value): string
    {
        $collapsed = preg_replace('/-{2,}/', '-', $value) ?? $value;

        return preg_replace('/_{2,}/', '_', $collapsed) ?? $collapsed;
    }

    private function asciiSafeDownloadFilename(string $filename): string
    {
        $basename = basename(str_replace(["\0", '"', "\r", "\n"], '', $filename));
        $safe = $this->stripUnsafeFilesystemCharacters($basename);

        return $safe !== '' ? $safe : 'document';
    }
}