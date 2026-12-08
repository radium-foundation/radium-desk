<?php

namespace App\Services\Customer360;

use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ProductReviewRequestAuditTrail
{
    public const EVENT_SENT = 'review_request.sent';

    public const EVENT_COPIED = 'review_request.copied';

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function record(
        Order $order,
        ?Incident $incident,
        User $actor,
        string $channel,
        string $target,
        ?string $productId,
        ?string $productName,
        ?string $recipient,
    ): ?AuditLog {
        $event = $channel === 'copy' ? self::EVENT_COPIED : self::EVENT_SENT;
        $auditable = $incident ?? $order;

        try {
            return $this->auditLogService->log(
                userId: $actor->id,
                event: $event,
                auditable: $auditable,
                newValues: [
                    'channel' => $channel,
                    'target' => $target,
                    'order_code' => $order->order_id,
                    'product_id' => $productId,
                    'product_name' => $productName,
                    'recipient' => $recipient,
                ],
            );
        } catch (Throwable $exception) {
            Log::warning('review_request.audit_failed', [
                'order_id' => $order->id,
                'actor_id' => $actor->id,
                'error' => $exception::class,
            ]);

            return null;
        }
    }

    public function sentLabel(?CarbonInterface $sentAt): ?string
    {
        if ($sentAt === null) {
            return null;
        }

        return 'Sent · '.$sentAt->timezone('Asia/Kolkata')->format('H:i');
    }

    public static function maskRecipient(?string $email, ?string $phone, string $channel): ?string
    {
        if ($channel === 'email' && filled($email)) {
            return StatutoryInvoiceShareAuditTrail::maskRecipient((string) $email);
        }

        if ($channel === 'whatsapp' && filled($phone)) {
            return StatutoryInvoiceShareAuditTrail::maskPhone((string) $phone);
        }

        return null;
    }
}
