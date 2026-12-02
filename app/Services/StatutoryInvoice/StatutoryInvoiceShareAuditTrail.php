<?php

namespace App\Services\StatutoryInvoice;

use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\Log;
use Throwable;

final class StatutoryInvoiceShareAuditTrail
{
    public const EVENT_EMAIL_SENT = 'statutory_invoice.email.sent';

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function recordEmailSent(
        Incident $incident,
        StatutoryInvoice $invoice,
        User $actor,
        string $recipientEmail,
    ): ?AuditLog {
        try {
            return $this->auditLogService->log(
                userId: $actor->id,
                event: self::EVENT_EMAIL_SENT,
                auditable: $incident,
                newValues: [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => (string) $invoice->invoice_number,
                    'order_id' => $incident->order_id,
                    'recipient' => self::maskRecipient($recipientEmail),
                ],
            );
        } catch (Throwable $exception) {
            Log::warning('statutory_invoice.email.audit_failed', [
                'incident_id' => $incident->id,
                'invoice_id' => $invoice->id,
                'actor_id' => $actor->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public static function maskRecipient(string $email): string
    {
        $email = trim($email);

        if ($email === '') {
            return 'unavailable';
        }

        if (! str_contains($email, '@')) {
            return 'redacted';
        }

        [, $domain] = explode('@', $email, 2);

        return '***@'.trim($domain);
    }
}
