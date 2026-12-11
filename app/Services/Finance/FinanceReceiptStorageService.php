<?php

namespace App\Services\Finance;

use App\Services\Storage\CloudflareR2Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FinanceReceiptStorageService
{
    public const DISK_R2 = 'r2';

    public const DISK_LOCAL = 'local';

    public function __construct(
        private readonly CloudflareR2Client $r2,
    ) {}

    /**
     * @return array{path: string, disk: string}
     */
    public function storeUploadedReceipt(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $key = sprintf(
            'finance/receipts/%s/%s/%s.%s',
            now()->format('Y'),
            now()->format('m'),
            (string) Str::uuid(),
            $ext,
        );

        $bytes = file_get_contents($file->getRealPath());
        if ($bytes === false) {
            throw new \RuntimeException('Unable to read uploaded receipt.');
        }

        $contentType = $file->getMimeType() ?: 'application/octet-stream';

        if ($this->r2->isConfigured()) {
            $this->r2->putObject($key, $bytes, $contentType);

            return ['path' => $key, 'disk' => self::DISK_R2];
        }

        Storage::disk(self::DISK_LOCAL)->put($key, $bytes);

        return ['path' => $key, 'disk' => self::DISK_LOCAL];
    }

    public function streamResponse(string $path, string $disk): \Symfony\Component\HttpFoundation\StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        if ($disk === self::DISK_R2 && $this->r2->isConfigured()) {
            return redirect()->away($this->r2->presignedGetUrl($path, 600));
        }

        if (! Storage::disk(self::DISK_LOCAL)->exists($path)) {
            abort(404);
        }

        return Storage::disk(self::DISK_LOCAL)->response($path);
    }
}