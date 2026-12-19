<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\IntakeChannel;
use App\Jobs\SendWhatsAppCloudOfflineAutoReplyJob;
use App\Jobs\SendWhatsAppCloudQaAutoReplyJob;
use App\Jobs\SyncWhatsAppCloudMediaJob;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\AutomationIdentityService;
use App\Services\Inbox\SecondaryContactLinkService;
use App\Services\Inbox\InboxLiveBroadcastService;
use App\Services\ServiceCasePriorityService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppCloudWebhookProcessor
{
    /** @var list<string> */
    private const MEDIA_MESSAGE_TYPES = ['image', 'document', 'audio', 'video', 'sticker'];

    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly WhatsAppCloudInboxService $inboxService,
        private readonly ServiceCasePriorityService $priorityService,
        private readonly AutomationIdentityService $automationIdentity,
        private readonly InboxLiveBroadcastService $inboxLiveBroadcast,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function process(array $payload): void
    {
        $entries = $payload['entry'] ?? [];
        if (! is_array($entries)) {
            return;
        }

        $configuredPhoneId = trim((string) config('whatsapp_cloud.phone_number_id'));

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $changes = $entry['changes'] ?? [];
            if (! is_array($changes)) {
                continue;
            }

            foreach ($changes as $change) {
                if (! is_array($change) || ($change['field'] ?? '') !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? [];
                if (! is_array($value)) {
                    continue;
                }

                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                if ($configuredPhoneId !== '' && $phoneNumberId !== $configuredPhoneId) {
                    continue;
                }

                $contactNames = $this->contactNameMap($value['contacts'] ?? []);
                $messages = $value['messages'] ?? [];
                if (is_array($messages)) {
                    foreach ($messages as $message) {
                        if (is_array($message)) {
                            $this->storeInboundMessage($message, $phoneNumberId, $contactNames, $value);
                        }
                    }
                }

                $statuses = $value['statuses'] ?? [];
                if (is_array($statuses)) {
                    foreach ($statuses as $status) {
                        if (is_array($status)) {
                            $this->applyStatusUpdate($status);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<int, mixed>  $contacts
     * @return array<string, string>
     */
    private function contactNameMap(array $contacts): array
    {
        $map = [];
        foreach ($contacts as $contact) {
            if (! is_array($contact)) {
                continue;
            }
            $waId = (string) ($contact['wa_id'] ?? '');
            $name = trim((string) ($contact['profile']['name'] ?? ''));
            if ($waId !== '') {
                $map[$waId] = $name !== '' ? $name : null;
            }
        }

        return array_filter($map, static fn (?string $name): bool => $name !== null && $name !== '');
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, string>  $contactNames
     * @param  array<string, mixed>  $valueContext
     */
    private function storeInboundMessage(
        array $message,
        string $phoneNumberId,
        array $contactNames,
        array $valueContext,
    ): void {
        $wamid = (string) ($message['id'] ?? '');
        if ($wamid === '') {
            return;
        }

        $waId = $this->phoneNormalizer->normalizeWaId((string) ($message['from'] ?? ''));
        $messageType = (string) ($message['type'] ?? 'unsupported');
        $parsed = $this->parseMessageBodyAndMedia($message, $messageType);
        $existing = WhatsAppCloudMessage::query()->where('wamid', $wamid)->first();
        $isSpamContact = WhatsAppCloudContact::query()
            ->where('wa_id', $waId)
            ->where('is_spam', true)
            ->exists();

        $shouldDispatchMedia = $parsed['media_id'] !== null
            && ! $isSpamContact
            && ($existing === null || in_array($existing->media_status, ['none', 'failed'], true));

        $attributes = [
            'phone_number_id' => $phoneNumberId,
            'wa_id' => $waId,
            'customer_phone' => $this->phoneNormalizer->customerPhoneFromWaId($waId),
            'contact_name' => $contactNames[$waId] ?? null,
            'direction' => 'inbound',
            'message_type' => $messageType,
            'body' => $parsed['body'],
            'context_wamid' => isset($message['context']['id']) ? (string) $message['context']['id'] : null,
            'media_id' => $parsed['media_id'],
            'media_mime' => $parsed['media_mime'],
            'media_sha256' => $parsed['media_sha256'],
            'media_filename' => $parsed['media_filename'],
            'delivery_status' => 'received',
            'raw_payload' => [
                'message' => $message,
                'metadata' => $valueContext['metadata'] ?? null,
            ],
        ];

        if ($parsed['media_id'] !== null && ($existing === null || in_array($existing->media_status, ['none', 'failed'], true))) {
            $attributes['media_status'] = $isSpamContact ? 'ignored' : 'pending';
        }

        $record = WhatsAppCloudMessage::query()->updateOrCreate(
            ['wamid' => $wamid],
            $attributes,
        );

        if ($existing === null && ! $isSpamContact && $record->direction === 'inbound') {
            try {
                app(SecondaryContactLinkService::class)->tryAutoLinkWhatsAppFromMessage($record);
            } catch (Throwable $autoLinkException) {
                Log::warning('whatsapp_cloud.secondary_auto_link_failed', [
                    'wa_id' => $waId,
                    'wamid' => $wamid,
                    'message' => $autoLinkException->getMessage(),
                ]);
            }
        }

        if ($shouldDispatchMedia) {
            SyncWhatsAppCloudMediaJob::dispatch($record->id)
                ->onQueue((string) config('whatsapp_cloud.media_queue', 'maintenance'));
        }

        if ($existing === null
            && config('whatsapp_cloud.offline_auto_reply_enabled')
            && ! $isSpamContact
            && $this->inboxService->inboundEligibleForOfflineAutoReply($record)) {
            SendWhatsAppCloudOfflineAutoReplyJob::dispatch($record->id);
        }

        if ($existing === null
            && config('whatsapp_cloud.qa_auto_reply_enabled')
            && ! $isSpamContact) {
            $minDelay = (int) config('whatsapp_cloud.qa_auto_reply_min_delay_seconds', 20);
            $maxDelay = (int) config('whatsapp_cloud.qa_auto_reply_max_delay_seconds', 50);
            $delaySeconds = $maxDelay > 0
                ? random_int(max(0, $minDelay), max($minDelay, $maxDelay))
                : 0;

            $pending = SendWhatsAppCloudQaAutoReplyJob::dispatch($record->id);
            if ($delaySeconds > 0) {
                $pending->delay(now()->addSeconds($delaySeconds));
            }
        }

        if ($existing === null && ! $isSpamContact) {
            $this->maybeBoostPriorityForInbound($record);
            $this->inboxService->assignOnInboundIfUnassigned($record);
            $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('inbound', $waId);
        }
    }

    private function maybeBoostPriorityForInbound(WhatsAppCloudMessage $record): void
    {
        try {
            $incident = $this->inboxService->resolveActiveOperationalIncidentForWa(
                $record->wa_id,
                $record->customer_phone,
            );

            if ($incident === null) {
                return;
            }

            $this->priorityService->applyInboundLinkBoost(
                $incident,
                IntakeChannel::WhatsApp,
                $this->automationIdentity->systemUser(),
            );
        } catch (Throwable $exception) {
            Log::warning('[WhatsApp Cloud] Inbound priority boost failed', [
                'wamid' => $record->wamid,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{body: ?string, media_id: ?string, media_mime: ?string, media_sha256: ?string, media_filename: ?string}
     */
    private function parseMessageBodyAndMedia(array $message, string $messageType): array
    {
        $body = null;
        $mediaId = null;
        $mediaMime = null;
        $mediaSha256 = null;
        $mediaFilename = null;

        if ($messageType === 'text') {
            $body = isset($message['text']['body']) ? (string) $message['text']['body'] : null;
        } elseif (in_array($messageType, self::MEDIA_MESSAGE_TYPES, true)) {
            $blob = $message[$messageType] ?? [];
            if (is_array($blob)) {
                $mediaId = isset($blob['id']) ? (string) $blob['id'] : null;
                $mediaMime = isset($blob['mime_type']) ? (string) $blob['mime_type'] : null;
                $mediaSha256 = isset($blob['sha256']) ? (string) $blob['sha256'] : null;
                $mediaFilename = isset($blob['filename']) ? (string) $blob['filename'] : null;
                $caption = isset($blob['caption']) ? (string) $blob['caption'] : null;
                $body = $caption;
            }
        } elseif ($messageType === 'button') {
            $body = isset($message['button']['text']) ? (string) $message['button']['text'] : null;
        } elseif ($messageType === 'interactive') {
            $interactive = $message['interactive'] ?? [];
            if (is_array($interactive)) {
                $body = isset($interactive['button_reply']['title'])
                    ? (string) $interactive['button_reply']['title']
                    : (isset($interactive['list_reply']['title']) ? (string) $interactive['list_reply']['title'] : null);
            }
        }

        return [
            'body' => $body,
            'media_id' => $mediaId,
            'media_mime' => $mediaMime,
            'media_sha256' => $mediaSha256,
            'media_filename' => $mediaFilename,
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function applyStatusUpdate(array $status): void
    {
        $wamid = (string) ($status['id'] ?? '');
        if ($wamid === '') {
            return;
        }

        $message = WhatsAppCloudMessage::query()->where('wamid', $wamid)->first();
        if ($message === null) {
            return;
        }

        $state = (string) ($status['status'] ?? '');
        $timestamp = isset($status['timestamp']) ? (int) $status['timestamp'] : null;
        $at = $timestamp !== null ? Carbon::createFromTimestamp($timestamp) : now();

        $updates = ['delivery_status' => $state];

        if ($state === 'sent') {
            $updates['sent_at'] = $at;
        } elseif ($state === 'delivered') {
            $updates['delivered_at'] = $at;
        } elseif ($state === 'read') {
            $updates['read_at'] = $at;
        } elseif ($state === 'failed') {
            $errors = $status['errors'] ?? [];
            $first = is_array($errors) && isset($errors[0]) && is_array($errors[0]) ? $errors[0] : [];
            $updates['error_code'] = isset($first['code']) ? (string) $first['code'] : null;
            $updates['error_message'] = isset($first['message'])
                ? (string) $first['message']
                : (isset($first['title']) ? (string) $first['title'] : null);
        }

        $message->fill($updates);
        $message->save();
    }
}