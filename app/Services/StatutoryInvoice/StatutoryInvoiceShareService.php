<?php

namespace App\Services\StatutoryInvoice;

use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Enums\WhatsAppTemplate;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Mail\StatutoryInvoiceMail;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\Interakt\WhatsAppTemplateDispatcher;
use App\Services\Notifications\NotificationChannelAvailabilityService;
use App\Services\Notifications\NotificationCustomerContactResolver;
use App\Services\Notifications\NotificationMailSender;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class StatutoryInvoiceShareService
{
    public function __construct(
        private readonly StatutoryDocumentService $documents,
        private readonly NotificationMailSender $mailSender,
        private readonly NotificationCustomerContactResolver $contacts,
        private readonly NotificationChannelAvailabilityService $channels,
        private readonly WhatsAppTemplateDispatcher $whatsApp,
        private readonly StatutoryInvoiceShareAuditTrail $auditTrail,
        private readonly StatutoryInvoiceProviderPdfUrl $providerPdfUrl,
    ) {}

    public function pdfBinary(StatutoryInvoice $invoice): string
    {
        $invoice->loadMissing('document');
        $document = $invoice->document;
        if ($document === null || $document->status !== StatutoryInvoiceDocumentStatus::Generated) {
            $document = $this->documents->generate($invoice);
        }

        if ($document->status !== StatutoryInvoiceDocumentStatus::Generated) {
            throw ValidationException::withMessages([
                'invoice' => 'The invoice PDF is not available.',
            ]);
        }

        return $this->documents->binary($document);
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function email(Incident $incident, StatutoryInvoice $invoice, User $actor): array
    {
        $incident->loadMissing('order');
        $recipient = $this->contacts->resolveEmail($incident->order);
        if ($recipient === null) {
            throw ValidationException::withMessages([
                'email' => 'Customer email address is not available.',
            ]);
        }

        if (! $this->mailSender->isEnabled()) {
            throw ValidationException::withMessages([
                'email' => 'Email delivery is disabled.',
            ]);
        }

        $binary = $this->pdfBinary($invoice);
        $result = $this->mailSender->send(
            $recipient,
            new StatutoryInvoiceMail(
                (string) $invoice->invoice_number,
                (string) ($invoice->buyer_name ?: $incident->order?->customer_name ?: 'Customer'),
                $binary,
            ),
        );

        if (! $result['success']) {
            Log::warning('statutory_invoice.email.failed', [
                'incident_id' => $incident->id,
                'invoice_id' => $invoice->id,
                'actor_id' => $actor->id,
            ]);

            throw ValidationException::withMessages([
                'email' => 'The invoice email could not be sent.',
            ]);
        }

        Log::info('statutory_invoice.email.sent', [
            'incident_id' => $incident->id,
            'invoice_id' => $invoice->id,
            'actor_id' => $actor->id,
        ]);

        $this->auditTrail->recordEmailSent($incident, $invoice, $actor, $recipient);

        return [
            'success' => true,
            'message' => 'Invoice emailed to the customer.',
        ];
    }

    /**
     * Auto-email an issued commerce GST invoice. Skips quietly when email is
     * missing/invalid, mail is disabled, the PDF is unavailable, or this
     * invoice was already emailed.
     *
     * @return array{success: bool, skipped: bool, message: string}
     */
    public function emailIssuedCommerceInvoice(StatutoryInvoice $invoice): array
    {
        $sourceType = StatutoryInvoiceSourceType::tryFrom((string) $invoice->source_type);
        if ($sourceType !== StatutoryInvoiceSourceType::CommerceOrder
            || $invoice->status !== StatutoryInvoiceStatus::Issued
            || $invoice->document_type !== StatutoryInvoiceDocumentType::TaxInvoice) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Invoice is not an issued commerce tax invoice.',
            ];
        }

        if ($this->auditTrail->hasEmailBeenSent($invoice)) {
            return [
                'success' => true,
                'skipped' => true,
                'message' => 'Invoice email was already sent.',
            ];
        }

        $commerce = CommerceOrder::query()
            ->where('source_id', $invoice->source_id)
            ->orderByDesc('id')
            ->first();
        $supportOrder = $invoice->support_order_id !== null
            ? Order::query()->find($invoice->support_order_id)
            : null;

        $recipient = $this->contacts->resolveEmail($commerce)
            ?? $this->contacts->resolveEmail($supportOrder);
        if ($recipient === null || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Customer email address is not available.',
            ];
        }

        if (! $this->mailSender->isEnabled()) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Email delivery is disabled.',
            ];
        }

        try {
            $binary = $this->pdfBinary($invoice);
        } catch (Throwable) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'The invoice PDF is not available.',
            ];
        }

        $result = $this->mailSender->send(
            $recipient,
            new StatutoryInvoiceMail(
                (string) $invoice->invoice_number,
                (string) ($invoice->buyer_name ?: $commerce?->customer_name ?: $supportOrder?->customer_name ?: 'Customer'),
                $binary,
            ),
        );

        if (! $result['success']) {
            Log::warning('statutory_invoice.email.failed', [
                'invoice_id' => $invoice->id,
                'actor_id' => null,
            ]);

            return [
                'success' => false,
                'skipped' => false,
                'message' => 'The invoice email could not be sent.',
            ];
        }

        Log::info('statutory_invoice.email.sent', [
            'invoice_id' => $invoice->id,
            'actor_id' => null,
        ]);

        $incident = $supportOrder !== null
            ? Incident::query()->where('order_id', $supportOrder->id)->latest('id')->first()
            : null;
        $this->auditTrail->recordEmailSent($incident, $invoice, null, $recipient);

        return [
            'success' => true,
            'skipped' => false,
            'message' => 'Invoice emailed to the customer.',
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function whatsapp(Incident $incident, StatutoryInvoice $invoice, User $actor): array
    {
        $incident->loadMissing('order');
        $availability = $this->channels->assessWhatsApp($incident->order, WhatsAppTemplate::StatutoryInvoice);
        if (! ($availability['available'] ?? false)) {
            throw ValidationException::withMessages([
                'whatsapp' => $availability['reason'] ?? 'WhatsApp invoice sharing is not configured.',
            ]);
        }

        $customerName = trim((string) ($incident->order?->customer_name ?: $invoice->buyer_name ?: 'Customer'));
        $invoiceNumber = trim((string) $invoice->invoice_number);
        $maskedPhone = StatutoryInvoiceShareAuditTrail::maskPhone((string) ($incident->order?->customer_phone ?? ''));

        if ($customerName === '' || $invoiceNumber === '') {
            throw ValidationException::withMessages([
                'whatsapp' => 'The invoice WhatsApp message could not be sent.',
            ]);
        }

        $lock = Cache::lock('statutory-invoice.whatsapp.'.$invoice->id, 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'whatsapp' => 'A WhatsApp invoice send is already in progress.',
            ]);
        }

        try {
            try {
                $this->pdfBinary($invoice);
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                Log::warning('statutory_invoice.whatsapp.pdf_unavailable', [
                    'incident_id' => $incident->id,
                    'invoice_id' => $invoice->id,
                    'actor_id' => $actor->id,
                    'exception' => $exception::class,
                ]);

                throw ValidationException::withMessages([
                    'whatsapp' => 'The invoice PDF is not available.',
                ]);
            }

            $result = $this->whatsApp->dispatch(
                WhatsAppTemplate::StatutoryInvoice,
                $incident,
                $actor,
                WhatsAppTemplateTriggerSource::Manual,
                [
                    'body_values' => [$customerName, $invoiceNumber],
                    'invoice_id' => $invoice->id,
                    'document_header' => [
                        'url' => $this->providerPdfUrl->temporaryUrl($invoice),
                        'file_name' => $this->providerPdfUrl->fileName($invoice),
                    ],
                ],
            );

            if (! $result->success) {
                Log::warning('statutory_invoice.whatsapp.failed', [
                    'incident_id' => $incident->id,
                    'invoice_id' => $invoice->id,
                    'actor_id' => $actor->id,
                    'recipient' => $maskedPhone,
                ]);

                throw ValidationException::withMessages([
                    'whatsapp' => $result->message ?? 'The invoice WhatsApp message could not be sent.',
                ]);
            }

            Log::info('statutory_invoice.whatsapp.sent', [
                'incident_id' => $incident->id,
                'invoice_id' => $invoice->id,
                'actor_id' => $actor->id,
                'recipient' => $maskedPhone,
            ]);

            $this->auditTrail->recordWhatsAppSent(
                $incident,
                $invoice,
                $actor,
                (string) ($incident->order?->customer_phone ?? ''),
            );

            return [
                'success' => true,
                'message' => 'Invoice shared on WhatsApp.',
            ];
        } finally {
            $lock->release();
        }
    }
}
