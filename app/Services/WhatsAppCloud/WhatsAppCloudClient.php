<?php

namespace App\Services\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WhatsAppCloudClient
{
    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ) {}

    public function sendText(string $toPhone, string $body, ?string $replyToWamid = null): WhatsAppCloudMessage
    {
        $phoneNumberId = (string) config('whatsapp_cloud.phone_number_id');
        $graphVersion = (string) config('whatsapp_cloud.graph_version');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($phoneNumberId === '' || $token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API is not fully configured.');
        }

        $to = $this->phoneNormalizer->toE164Digits($toPhone);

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
            'raw_payload' => ['request' => $payload, 'response' => $json],
        ]);
    }
}