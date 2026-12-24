<?php

namespace App\Services\Upi;

use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Illuminate\Support\Facades\Log;
use Throwable;

final class UpiWhatsappQrDeliveryService
{
    public const TEMPLATE_NAME = 'radium_upi_payment_request';

    public function __construct(
        private readonly WhatsAppCloudClient $whatsApp,
        private readonly WhatsAppCloudInboxService $inbox,
    ) {}

    /**
     * @return array{mode: string, message: WhatsAppCloudMessage}
     */
    public function deliver(
        string $customerPhone,
        string $png,
        string $amountFormatted,
        string $vpa,
        string $publicRef,
        string $customerName,
        User $actor,
    ): array {
        $caption = UpiWhatsappCaption::forPayment($amountFormatted, $vpa, $publicRef);
        $filename = $publicRef.'.png';

        if ($this->inbox->customerPhoneWithin24HourServiceWindow($customerPhone)) {
            try {
                $message = $this->whatsApp->sendMedia(
                    $customerPhone,
                    'image',
                    $png,
                    'image/png',
                    $filename,
                    $caption,
                    $actor->id,
                );

                return ['mode' => 'direct_media', 'message' => $message];
            } catch (Throwable $e) {
                if (! WhatsAppCloudClient::isOutsideServiceWindowError($e)) {
                    throw $e;
                }

                Log::info('UPI QR WhatsApp direct media rejected; falling back to utility template', [
                    'public_ref' => $publicRef,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $languageCode = (string) config('whatsapp_cloud.upi_payment_request_template_language', 'en');
        $displayName = trim($customerName) !== '' ? trim($customerName) : 'Customer';

        $message = $this->whatsApp->sendTemplateWithImageHeader(
            $customerPhone,
            self::TEMPLATE_NAME,
            $png,
            'image/png',
            $filename,
            $languageCode,
            [
                $displayName,
                $amountFormatted,
                $vpa,
                $publicRef,
            ],
            $actor->id,
        );

        return ['mode' => 'utility_template', 'message' => $message];
    }
}
