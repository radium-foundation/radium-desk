<?php

namespace App\Services\Bonvoice;

use App\Models\BonvoiceCallEvent;
use App\Models\BonvoiceWebhookLog;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Illuminate\Support\Facades\DB;

class BonvoiceWebhookProcessorService
{
    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly BonvoiceWebhookPayloadParser $payloadParser,
        private readonly BonvoiceCallEventStore $callEventStore,
        private readonly BonvoiceLiveCallAssistService $liveCallAssistService,
        private readonly BonvoiceMissedCallRecoveryService $missedCallRecoveryService,
        private readonly BonvoiceIncomingCallLatency $incomingCallLatency,
        private readonly WhatsAppCloudInboxService $whatsAppCloudInboxService,
    ) {}

    public function process(
        BonvoiceWebhookLog $webhookLog,
        ?BonvoiceWebhookProcessOptions $options = null,
    ): BonvoiceWebhookLog {
        $options ??= new BonvoiceWebhookProcessOptions;
        $payload = $webhookLog->payload ?? [];

        try {
            if ($this->payloadParser->hasRequiredIdentifiers($payload)) {
                $this->incomingCallLatency->setCallId($this->payloadParser->callId($payload));
            }

            $previousStatus = null;
            $previousCallType = null;

            $callEvent = $this->incomingCallLatency->measure(
                BonvoiceIncomingCallLatency::STAGE_PROCESS,
                function () use ($webhookLog, $payload, &$previousStatus, &$previousCallType): BonvoiceCallEvent {
                    if ($this->payloadParser->hasRequiredIdentifiers($payload)) {
                        $previous = BonvoiceCallEvent::query()
                            ->where('call_id', $this->payloadParser->callId($payload))
                            ->where('leg', $this->payloadParser->leg($payload))
                            ->first(['status', 'call_type']);

                        $previousStatus = $previous?->status;
                        $previousCallType = $previous?->call_type;
                    }

                    return DB::transaction(function () use ($webhookLog, $payload): BonvoiceCallEvent {
                        if (! $this->payloadParser->hasRequiredIdentifiers($payload)) {
                            throw new \RuntimeException('BonVoice webhook payload is missing callID.');
                        }

                        $callEvent = $this->callEventStore->upsertFromWebhook($payload, $webhookLog->id);
                        $this->markProcessed($webhookLog);

                        return $callEvent;
                    });
                },
            );

            if (! $options->suppressNotifications) {
                $this->liveCallAssistService->maybeNotify($callEvent);
                $this->liveCallAssistService->maybeBroadcastAnsweredAutoOpen(
                    $callEvent,
                    $previousStatus,
                    $previousCallType,
                );
                $this->liveCallAssistService->maybeBroadcastMissedPopupDismiss(
                    $callEvent,
                    $previousStatus,
                    $previousCallType,
                );
            }

            if (! $options->suppressRecovery) {
                $this->missedCallRecoveryService->process($callEvent, $previousStatus, $previousCallType);
            }

            $this->whatsAppCloudInboxService->assignOnAnsweredBonvoiceCallIfUnassigned($callEvent);

            return $webhookLog->fresh();
        } catch (\Throwable $exception) {
            $webhookLog->update([
                'processing_status' => self::STATUS_FAILED,
                'processing_error' => $exception->getMessage(),
                'processed_at' => now(),
            ]);

            throw $exception;
        }
    }

    private function markProcessed(BonvoiceWebhookLog $webhookLog): void
    {
        $webhookLog->update([
            'processing_status' => self::STATUS_PROCESSED,
            'processing_error' => null,
            'processed_at' => now(),
        ]);
    }
}
