<?php

namespace App\Services\Upi;

use App\Enums\PosPaymentIntentStatus;
use App\Models\PosPaymentIntent;
use App\Models\User;
use App\Services\Pos\PosUpiIntentService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PosUpiIntentQrDeliveryService
{
    public function __construct(
        private readonly PosUpiIntentService $intents,
        private readonly UpiQrCardRenderer $qrCards,
        private readonly UpiWhatsappQrDeliveryService $whatsappDelivery,
    ) {}

    public function renderQrPng(PosPaymentIntent $intent): string
    {
        return $this->qrCards->render(
            $intent->upi_uri,
            (string) $intent->amount,
            $intent->vpa_snapshot,
            $intent->public_ref,
        );
    }

    public function sendViaWhatsApp(PosPaymentIntent $intent, User $actor): PosPaymentIntent
    {
        $intent = $this->intents->refreshExpiry($intent, $actor);

        if ($intent->status !== PosPaymentIntentStatus::Pending) {
            throw ValidationException::withMessages([
                'intent' => 'Only pending UPI intents can be sent on WhatsApp.',
            ]);
        }

        $phone = trim($intent->customer_phone);
        if ($phone === '') {
            throw ValidationException::withMessages([
                'customer_phone' => 'This intent has no customer phone for WhatsApp delivery.',
            ]);
        }

        $png = $this->renderQrPng($intent);

        try {
            $this->whatsappDelivery->deliver(
                $phone,
                $png,
                (string) $intent->amount,
                $intent->vpa_snapshot,
                $intent->public_ref,
                $intent->customer_name ?? 'Customer',
                $actor,
            );
        } catch (Throwable $e) {
            Log::warning('POS UPI QR WhatsApp send failed', [
                'intent_id' => $intent->id,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'whatsapp' => 'WhatsApp could not deliver the QR image: '.$e->getMessage(),
            ]);
        }

        return $intent;
    }
}
