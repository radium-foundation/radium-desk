<?php

namespace App\Jobs;

use App\Models\WhatsAppCloudMessage;
use App\Services\Storage\CloudflareR2Client;
use App\Services\WhatsAppCloud\WhatsAppMediaAutoReadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SyncWhatsAppCloudMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(CloudflareR2Client $r2Client): void
    {
        $message = WhatsAppCloudMessage::query()->find($this->messageId);
        if ($message === null) {
            return;
        }

        if ($message->media_id === null || $message->media_id === '') {
            return;
        }

        if ($message->media_status === 'synced') {
            return;
        }

        if (! $r2Client->isConfigured()) {
            $this->markFailed($message, 'r2_not_configured', 'Cloudflare R2 is not configured.');

            return;
        }

        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');
        $maxBytes = (int) config('whatsapp_cloud.max_media_bytes', 26214400);

        $metaUrl = sprintf('https://graph.facebook.com/%s/%s', $graphVersion, $message->media_id);
        $metaResponse = Http::withToken($token)->acceptJson()->timeout(30)->get($metaUrl);
        if (! $metaResponse->successful()) {
            throw new RuntimeException(sprintf(
                'Meta media metadata fetch failed: HTTP %d',
                $metaResponse->status(),
            ));
        }

        $meta = $metaResponse->json();
        if (! is_array($meta)) {
            throw new RuntimeException('Meta media metadata response was not JSON.');
        }

        $downloadUrl = (string) ($meta['url'] ?? '');
        $fileSize = isset($meta['file_size']) ? (int) $meta['file_size'] : null;
        $mimeType = isset($meta['mime_type']) ? (string) $meta['mime_type'] : (string) ($message->media_mime ?? 'application/octet-stream');

        if ($downloadUrl === '') {
            $this->markFailed($message, 'missing_download_url', 'Meta media URL was missing from metadata response.');

            return;
        }

        if ($fileSize !== null && $fileSize > $maxBytes) {
            $this->markFailed(
                $message,
                'media_too_large',
                sprintf('Media size %d exceeds limit %d bytes.', $fileSize, $maxBytes),
            );

            return;
        }

        $binaryResponse = Http::withToken($token)
            ->timeout(30)
            ->withOptions(['stream' => true])
            ->get($downloadUrl);

        if (! $binaryResponse->successful()) {
            throw new RuntimeException(sprintf(
                'Meta media download failed: HTTP %d',
                $binaryResponse->status(),
            ));
        }

        $bytes = $binaryResponse->body();
        $actualSize = strlen($bytes);
        if ($actualSize > $maxBytes) {
            $this->markFailed(
                $message,
                'media_too_large',
                sprintf('Downloaded media size %d exceeds limit %d bytes.', $actualSize, $maxBytes),
            );

            return;
        }

        $ext = $this->extensionFor($message, $mimeType);
        $key = sprintf(
            'whatsapp/%s/%s/%s.%s',
            now()->format('Y'),
            now()->format('m'),
            $message->wamid,
            $ext,
        );

        $r2Client->putObject($key, $bytes, $mimeType);

        $message->media_r2_key = $key;
        $message->media_size_bytes = $actualSize;
        $message->media_status = 'synced';
        $message->media_mime = $mimeType;
        $message->error_code = null;
        $message->error_message = null;

        if ($message->message_type === 'video') {
            $days = max(1, (int) config('whatsapp_cloud.video_retention_days', 75));
            $message->media_expires_at = now()->addDays($days);
        }

        $message->save();

        $this->autoReadMedia($message, $bytes);
    }

    /**
     * Best-effort follow-up. Media is already synced, so nothing here may escape.
     */
    private function autoReadMedia(WhatsAppCloudMessage $message, string $bytes): void
    {
        try {
            if (! config('whatsapp_cloud.media_auto_read.enabled', false) || $message->direction !== 'inbound') {
                return;
            }

            app(WhatsAppMediaAutoReadService::class)->handle($message, $bytes);
        } catch (Throwable $exception) {
            try {
                Log::debug('whatsapp_cloud.media_auto_read_failed', [
                    'message_id' => $message->id,
                    'exception' => $exception::class,
                ]);
            } catch (Throwable) {
                // Logging must not fail a completed media sync either.
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        $message = WhatsAppCloudMessage::query()->find($this->messageId);
        if ($message === null) {
            return;
        }

        $this->markFailed($message, 'job_failed', $exception?->getMessage() ?? 'Unknown error');
    }

    private function markFailed(WhatsAppCloudMessage $message, string $code, string $errorMessage): void
    {
        $message->media_status = 'failed';
        $message->error_code = $code;
        $message->error_message = $errorMessage;
        $message->save();
    }

    private function extensionFor(WhatsAppCloudMessage $message, string $mimeType): string
    {
        if ($message->media_filename !== null && $message->media_filename !== '') {
            $ext = pathinfo($message->media_filename, PATHINFO_EXTENSION);
            if (is_string($ext) && $ext !== '') {
                return Str::lower($ext);
            }
        }

        return match (true) {
            str_contains($mimeType, 'jpeg') => 'jpg',
            str_contains($mimeType, 'png') => 'png',
            str_contains($mimeType, 'webp') => 'webp',
            str_contains($mimeType, 'pdf') => 'pdf',
            str_contains($mimeType, 'ogg') => 'ogg',
            str_contains($mimeType, 'mpeg') => 'mp3',
            str_contains($mimeType, 'mp4') => 'mp4',
            default => 'bin',
        };
    }
}
