<?php

namespace App\Services\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use App\Services\Storage\CloudflareR2Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class WhatsAppCloudClient
{
    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly CloudflareR2Client $r2Client,
    ) {}

    public function sendText(
        string $toPhone,
        string $body,
        ?string $replyToWamid = null,
        ?int $sentByUserId = null,
        bool $isAutoReply = false,
        bool $preserveWaId = false,
    ): WhatsAppCloudMessage {
        $phoneNumberId = (string) config('whatsapp_cloud.phone_number_id');
        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($phoneNumberId === '' || $token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API is not fully configured.');
        }

        $to = $this->resolveOutboundRecipient($toPhone, $preserveWaId);

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];

        if ($replyToWamid !== null && $replyToWamid !== '') {
            $payload['context'] = ['message_id' => $replyToWamid];
        }

        $json = $this->postMessages($graphVersion, $phoneNumberId, $token, $payload);
        $wamid = is_array($json) ? (string) ($json['messages'][0]['id'] ?? '') : '';
        if ($wamid === '') {
            throw new RuntimeException('Meta WhatsApp send succeeded but no message id was returned.');
        }

        $waId = $this->phoneNormalizer->normalizeWaId($to);

        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => $phoneNumberId,
            'wa_id' => $waId,
            'customer_phone' => $this->phoneNormalizer->customerPhoneFromWaId($waId),
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => $body,
            'context_wamid' => $replyToWamid,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'sent_at' => now(),
            'sent_by_user_id' => $sentByUserId,
            'is_auto_reply' => $isAutoReply,
            'raw_payload' => ['request' => $payload, 'response' => $json],
        ]);
    }

    /**
     * @param  list<string>  $bodyParameters
     * @param  null|array{link: string, filename?: string}  $documentHeader
     * @param  null|array{id: string}  $imageHeader
     * @param  null|list<string>  $urlButtonParameters
     */
    public function sendTemplate(
        string $toPhone,
        string $templateName,
        string $languageCode = 'en',
        array $bodyParameters = [],
        ?array $documentHeader = null,
        ?array $imageHeader = null,
        ?array $urlButtonParameters = null,
        ?int $sentByUserId = null,
        bool $preserveWaId = false,
    ): WhatsAppCloudMessage {
        $phoneNumberId = (string) config('whatsapp_cloud.phone_number_id');
        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($phoneNumberId === '' || $token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API is not fully configured.');
        }

        $to = $this->resolveOutboundRecipient($toPhone, $preserveWaId);
        $components = [];

        if ($imageHeader !== null && filled($imageHeader['id'] ?? null)) {
            $components[] = [
                'type' => 'header',
                'parameters' => [[
                    'type' => 'image',
                    'image' => ['id' => (string) $imageHeader['id']],
                ]],
            ];
        } elseif ($documentHeader !== null && filled($documentHeader['link'] ?? null)) {
            $document = [
                'type' => 'document',
                'document' => [
                    'link' => (string) $documentHeader['link'],
                ],
            ];
            if (filled($documentHeader['filename'] ?? null)) {
                $document['document']['filename'] = (string) $documentHeader['filename'];
            }
            $components[] = [
                'type' => 'header',
                'parameters' => [$document],
            ];
        }

        if ($bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(
                    static fn (string $text): array => ['type' => 'text', 'text' => $text],
                    $bodyParameters,
                ),
            ];
        }

        if ($urlButtonParameters !== null && $urlButtonParameters !== []) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => array_map(
                    static fn (string $text): array => ['type' => 'text', 'text' => $text],
                    $urlButtonParameters,
                ),
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $languageCode],
            ],
        ];

        if ($components !== []) {
            $payload['template']['components'] = $components;
        }

        $json = $this->postMessages($graphVersion, $phoneNumberId, $token, $payload);
        $wamid = (string) ($json['messages'][0]['id'] ?? '');
        if ($wamid === '') {
            throw new RuntimeException('Meta WhatsApp send succeeded but no message id was returned.');
        }

        $waId = $this->phoneNormalizer->normalizeWaId($to);
        $storedBody = app(WhatsAppCloudInboxService::class)
            ->formatTemplateBodyForStorage($templateName, $bodyParameters);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => $phoneNumberId,
            'wa_id' => $waId,
            'customer_phone' => $this->phoneNormalizer->customerPhoneFromWaId($waId),
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => $storedBody,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'sent_at' => now(),
            'sent_by_user_id' => $sentByUserId,
            'is_auto_reply' => false,
            'raw_payload' => ['request' => $payload, 'response' => $json],
        ]);

        app(WhatsAppCloudInboxService::class)->forgetNeedsReplyCountsCache();

        return $message;
    }

    /**
     * @param  list<string>  $bodyParameters
     */
    public function sendTemplateWithImageHeader(
        string $toPhone,
        string $templateName,
        string $binaryContent,
        string $mimeType,
        string $filename,
        string $languageCode,
        array $bodyParameters,
        ?int $sentByUserId = null,
    ): WhatsAppCloudMessage {
        $phoneNumberId = (string) config('whatsapp_cloud.phone_number_id');
        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($phoneNumberId === '' || $token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API is not fully configured.');
        }

        $mediaId = $this->uploadMedia($graphVersion, $phoneNumberId, $token, $binaryContent, $mimeType, $filename, 'image');

        return $this->sendTemplate(
            $toPhone,
            $templateName,
            $languageCode,
            $bodyParameters,
            null,
            ['id' => $mediaId],
            null,
            $sentByUserId,
        );
    }

    public static function isOutsideServiceWindowError(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, '131047')
            || str_contains($message, 're-engagement')
            || str_contains($message, '24 hour')
            || str_contains($message, '24-hour');
    }

    public function sendMedia(
        string $toPhone,
        string $mediaType,
        string $binaryContent,
        string $mimeType,
        string $filename,
        ?string $caption = null,
        ?int $sentByUserId = null,
        bool $preserveWaId = false,
        bool $isAutoReply = false,
    ): WhatsAppCloudMessage {
        if (! in_array($mediaType, ['image', 'document'], true)) {
            throw new RuntimeException('Unsupported outbound media type: '.$mediaType);
        }

        $phoneNumberId = (string) config('whatsapp_cloud.phone_number_id');
        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($phoneNumberId === '' || $token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API is not fully configured.');
        }

        $to = $this->resolveOutboundRecipient($toPhone, $preserveWaId);
        $mediaId = $this->uploadMedia($graphVersion, $phoneNumberId, $token, $binaryContent, $mimeType, $filename, $mediaType);

        $mediaPayload = ['id' => $mediaId];
        if ($mediaType === 'document') {
            $mediaPayload['filename'] = $filename;
        }
        if ($caption !== null && $caption !== '' && in_array($mediaType, ['image', 'document'], true)) {
            $mediaPayload['caption'] = $caption;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => $mediaType,
            $mediaType => $mediaPayload,
        ];

        $json = $this->postMessages($graphVersion, $phoneNumberId, $token, $payload);
        $wamid = (string) ($json['messages'][0]['id'] ?? '');
        if ($wamid === '') {
            throw new RuntimeException('Meta WhatsApp send succeeded but no message id was returned.');
        }

        $waId = $this->phoneNormalizer->normalizeWaId($to);
        $sizeBytes = strlen($binaryContent);
        $r2Key = null;
        $mediaStatus = 'none';

        if ($this->r2Client->isConfigured()) {
            $ext = pathinfo($filename, PATHINFO_EXTENSION);
            if ($ext === '' || $ext === false) {
                $ext = $mediaType === 'image' ? 'jpg' : 'pdf';
            }
            $r2Key = sprintf(
                'whatsapp-cloud/outbound/%s/%s/%s.%s',
                now()->format('Y'),
                now()->format('m'),
                (string) Str::uuid(),
                strtolower((string) $ext),
            );
            $this->r2Client->putObject($r2Key, $binaryContent, $mimeType);
            $mediaStatus = 'synced';
        }

        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => $phoneNumberId,
            'wa_id' => $waId,
            'customer_phone' => $this->phoneNormalizer->customerPhoneFromWaId($waId),
            'direction' => 'outbound',
            'message_type' => $mediaType,
            'body' => $caption,
            'media_id' => $mediaId,
            'media_mime' => $mimeType,
            'media_filename' => $filename,
            'media_r2_key' => $r2Key,
            'media_size_bytes' => $sizeBytes,
            'media_status' => $mediaStatus,
            'delivery_status' => 'sent',
            'sent_at' => now(),
            'sent_by_user_id' => $sentByUserId,
            'is_auto_reply' => $isAutoReply,
            'raw_payload' => ['request' => $payload, 'response' => $json],
        ]);
    }

    /**
     * Digits-only recipient for Meta. Thread replies pass $preserveWaId so a 10-digit
     * international wa_id (for example Singapore 65 + 8 digits) is not prefixed with 91.
     * Even without that flag, an exact 10-digit wa_id already stored on a message is kept.
     * A raw 10-digit Indian local number with no matching wa_id row still becomes 91 + digits.
     */
    private function resolveOutboundRecipient(string $toPhone, bool $preserveWaId): string
    {
        $digits = $this->phoneNormalizer->normalizeWaId($toPhone);

        if ($preserveWaId || $this->tenDigitWaIdAlreadyExists($digits)) {
            return $digits;
        }

        return $this->phoneNormalizer->toE164Digits($toPhone);
    }

    private function tenDigitWaIdAlreadyExists(string $digits): bool
    {
        if (strlen($digits) !== 10) {
            return false;
        }

        return WhatsAppCloudMessage::query()->where('wa_id', $digits)->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function postMessages(string $graphVersion, string $phoneNumberId, string $token, array $payload): array
    {
        $url = sprintf('https://graph.facebook.com/%s/%s/messages', $graphVersion, $phoneNumberId);
        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(30)
            ->post($url, $payload);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Meta WhatsApp send failed: HTTP %d %s',
                $response->status(),
                $response->body(),
            ));
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function uploadMedia(
        string $graphVersion,
        string $phoneNumberId,
        string $token,
        string $binaryContent,
        string $mimeType,
        string $filename,
        string $mediaType,
    ): string {
        $url = sprintf('https://graph.facebook.com/%s/%s/media', $graphVersion, $phoneNumberId);
        $response = Http::withToken($token)
            ->timeout(60)
            ->attach('file', $binaryContent, $filename, ['Content-Type' => $mimeType])
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'type' => $mediaType,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Meta WhatsApp media upload failed: HTTP %d %s',
                $response->status(),
                $response->body(),
            ));
        }

        $mediaId = (string) ($response->json('id') ?? '');
        if ($mediaId === '') {
            throw new RuntimeException('Meta WhatsApp media upload succeeded but no media id was returned.');
        }

        return $mediaId;
    }

    /**
     * @param  list<string>  $bodyParameters
     * @param  null|array{link: string, filename?: string}  $documentHeader
     * @param  null|list<string>  $urlButtonParameters
     */
    /**
     * @return list<array<string, mixed>>
     */
    public function listApprovedTemplates(): array
    {
        $wabaId = (string) config('whatsapp_cloud.waba_id');
        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($wabaId === '' || $token === '') {
            throw new RuntimeException('Meta WhatsApp WABA ID or access token is not configured.');
        }

        $url = sprintf(
            'https://graph.facebook.com/%s/%s/message_templates?status=APPROVED&limit=100&fields=name,language,category,status,components',
            $graphVersion,
            $wabaId,
        );

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(30)
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Meta WhatsApp template list failed: HTTP %d %s',
                $response->status(),
                $response->body(),
            ));
        }

        $data = $response->json('data');

        return is_array($data) ? $data : [];
    }

    private function compactTemplatePreview(
        array $bodyParameters,
        ?array $documentHeader,
        ?array $urlButtonParameters,
    ): string {
        $parts = [];
        if ($bodyParameters !== []) {
            $parts[] = 'body:'.implode('|', array_map(static fn (string $v): string => Str::limit($v, 24), $bodyParameters));
        }
        if ($documentHeader !== null && filled($documentHeader['link'] ?? null)) {
            $parts[] = 'doc:'.Str::limit((string) $documentHeader['link'], 32);
        }
        if ($urlButtonParameters !== null && $urlButtonParameters !== []) {
            $parts[] = 'btn:'.implode('|', array_map(static fn (string $v): string => Str::limit($v, 24), $urlButtonParameters));
        }

        return implode('; ', $parts);
    }
}
