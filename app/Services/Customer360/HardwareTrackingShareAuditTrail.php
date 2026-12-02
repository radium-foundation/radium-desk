<?php

namespace App\Services\Customer360;

use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HardwareTrackingShareAuditTrail
{
    public const EVENT_EMAIL_SENT = 'hardware_tracking.email.sent';

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function recordEmailSent(
        Incident $incident,
        User $actor,
        string $recipientEmail,
        string $awb,
    ): ?AuditLog {
        try {
            return $this->auditLogService->log(
                userId: $actor->id,
                event: self::EVENT_EMAIL_SENT,
                auditable: $incident,
                newValues: [
                    'order_id' => $incident->order_id,
                    'awb' => $awb,
                    'recipient' => StatutoryInvoiceShareAuditTrail::maskRecipient($recipientEmail),
                ],
            );
        } catch (Throwable $exception) {
            Log::warning('hardware_tracking.email.audit_failed', [
                'incident_id' => $incident->id,
                'actor_id' => $actor->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
