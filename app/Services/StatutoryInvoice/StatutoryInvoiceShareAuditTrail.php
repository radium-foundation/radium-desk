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

    public const EVENT_WHATSAPP_SENT = 'statutory_invoice.whatsapp.sent';

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function hasEmailBeenSent(StatutoryInvoice $invoice): bool
    {
        return AuditLog::query()
            ->where('event', self::EVENT_EMAIL_SENT)
            ->where('new_values->invoice_id', $invoice->id)
            ->exists();
    }

    public function recordEmailSent(
        ?Incident $incident,
        StatutoryInvoice $invoice,
        ?User $actor,
        string $recipientEmail,
    ): ?AuditLog {
        try {
            return $this->auditLogService->log(
                userId: $actor?->id,
                event: self::EVENT_EMAIL_SENT,
                auditable: $incident ?? $invoice,
                newValues: [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => (string) $invoice->invoice_number,
                    'order_id' => $incident?->order_id ?? $invoice->support_order_id,
                    'recipient' => self::maskRecipient($recipientEmail),
                ],
            );
        } catch (Throwable $exception) {
            Log::warning('statutory_invoice.email.audit_failed', [
                'incident_id' => $incident?->id,
                'invoice_id' => $invoice->id,
                'actor_id' => $actor?->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function recordWhatsAppSent(
        Incident $incident,
        StatutoryInvoice $invoice,
        User $actor,
        string $recipientPhone,
    ): ?AuditLog {
        try {
            return $this->auditLogService->log(
                userId: $actor->id,
                event: self::EVENT_WHATSAPP_SENT,
                auditable: $incident,
                newValues: [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => (string) $invoice->invoice_number,
                    'order_id' => $incident->order_id,
                    'recipient' => self::maskPhone($recipientPhone),
                ],
            );
        } catch (Throwable $exception) {
            Log::warning('statutory_invoice.whatsapp.audit_failed', [
                'incident_id' => $incident->id,
                'invoice_id' => $invoice->id,
                'actor_id' => $actor->id,
                'error' => $exception::class,
            ]);

            return null;
        }
    }

    public static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) < 4) {
            return 'redacted';
        }

        return str_repeat('*', strlen($digits) - 2).substr($digits, -2);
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
