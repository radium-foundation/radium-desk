<?php

namespace App\Services\Customer360;

use App\Enums\WhatsAppTemplate;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Mail\HardwareTrackingUpdateMail;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Interakt\WhatsAppTemplateDispatcher;
use App\Services\Notifications\NotificationChannelAvailabilityService;
use App\Services\Notifications\NotificationCustomerContactResolver;
use App\Services\Notifications\NotificationMailSender;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use App\Support\HardwareFulfilment\HardwareFulfilmentCustomer360Presenter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class Customer360HardwareTrackingShareService
{
    public function __construct(
        private readonly NotificationCustomerContactResolver $contacts,
        private readonly NotificationMailSender $mailSender,
        private readonly HardwareTrackingShareAuditTrail $auditTrail,
        private readonly HardwareFulfilmentCustomer360Presenter $presenter,
        private readonly NotificationChannelAvailabilityService $channels,
        private readonly WhatsAppTemplateDispatcher $whatsApp,
    ) {}

    /**
     * @return array{success: bool, message: string}
     */
    public function email(Incident $incident, User $actor): array
    {
        $incident->loadMissing('order');
        $order = $incident->order;
        if ($order === null) {
            throw ValidationException::withMessages([
                'order' => 'Service case is not linked to an order.',
            ]);
        }

        $package = $this->resolveShareablePackage($order, $incident, $actor);
        if ($package === null) {
            throw ValidationException::withMessages([
                'tracking' => 'No trackable package is available for this order.',
            ]);
        }

        $recipient = $this->contacts->resolveEmail($order);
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

        $body = trim((string) ($package['copy_summary'] ?? ''));
        if ($body === '') {
            throw ValidationException::withMessages([
                'tracking' => 'Tracking details are not available to send.',
            ]);
        }

        $customerName = trim((string) ($order->customer_name ?: 'Customer'));
        $awb = trim((string) ($package['awb'] ?? ''));

        $result = $this->mailSender->send(
            $recipient,
            new HardwareTrackingUpdateMail($customerName, $body),
        );

        if (! $result['success']) {
            Log::warning('hardware_tracking.email.failed', [
                'incident_id' => $incident->id,
                'actor_id' => $actor->id,
            ]);

            throw ValidationException::withMessages([
                'email' => 'The tracking update email could not be sent.',
            ]);
        }

        Log::info('hardware_tracking.email.sent', [
            'incident_id' => $incident->id,
            'actor_id' => $actor->id,
        ]);

        $this->auditTrail->recordEmailSent($incident, $actor, $recipient, $awb);

        return [
            'success' => true,
            'message' => 'Tracking update emailed to the customer.',
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function whatsapp(Incident $incident, User $actor): array
    {
        $incident->loadMissing('order');
        $order = $incident->order;
        if ($order === null) {
            throw ValidationException::withMessages([
                'order' => 'Service case is not linked to an order.',
            ]);
        }

        $availability = $this->channels->assessWhatsApp($order, WhatsAppTemplate::OrderTrackingUpdate);
        if (! ($availability['available'] ?? false)) {
            throw ValidationException::withMessages([
                'whatsapp' => $availability['reason'] ?? 'WhatsApp tracking updates are not configured.',
            ]);
        }

        $package = $this->resolveShareablePackage($order, $incident, $actor);
        if ($package === null) {
            throw ValidationException::withMessages([
                'tracking' => 'No trackable package is available for this order.',
            ]);
        }

        $bodyValues = $this->trackingBodyValues($order, $package);
        $maskedPhone = StatutoryInvoiceShareAuditTrail::maskPhone((string) $order->customer_phone);
        $awb = trim((string) ($package['awb'] ?? ''));

        $lock = Cache::lock('hardware-tracking.whatsapp.'.$incident->id, 30);
        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'whatsapp' => 'A WhatsApp tracking update is already in progress.',
            ]);
        }

        try {
            $result = $this->whatsApp->dispatch(
                WhatsAppTemplate::OrderTrackingUpdate,
                $incident,
                $actor,
                WhatsAppTemplateTriggerSource::Manual,
                [
                    'body_values' => $bodyValues,
                    'shipment_awb' => $awb,
                ],
            );

            if (! $result->success) {
                Log::warning('hardware_tracking.whatsapp.failed', [
                    'incident_id' => $incident->id,
                    'actor_id' => $actor->id,
                    'recipient' => $maskedPhone,
                ]);

                throw ValidationException::withMessages([
                    'whatsapp' => $result->message ?? 'The tracking update could not be sent on WhatsApp.',
                ]);
            }

            Log::info('hardware_tracking.whatsapp.sent', [
                'incident_id' => $incident->id,
                'actor_id' => $actor->id,
                'recipient' => $maskedPhone,
            ]);

            $this->auditTrail->recordWhatsAppSent($incident, $actor, (string) $order->customer_phone, $awb);

            return [
                'success' => true,
                'message' => 'Tracking update sent on WhatsApp.',
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $package
     * @return list<string>
     */
    private function trackingBodyValues(Order $order, array $package): array
    {
        $values = [
            $this->nonEmpty((string) ($order->customer_name ?? ''), 'Customer'),
            $this->nonEmpty((string) ($order->order_id ?? ''), 'Order ID not available'),
            $this->nonEmpty((string) ($package['status_label'] ?? ''), 'Status not available'),
            $this->nonEmpty((string) ($package['courier'] ?? ''), 'Courier not available'),
            $this->nonEmpty((string) ($package['awb'] ?? ''), 'AWB not available'),
            $this->latestUpdate($package),
        ];

        foreach ($values as $value) {
            if (trim($value) === '') {
                throw ValidationException::withMessages([
                    'whatsapp' => 'Tracking details are not available to send.',
                ]);
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $package
     */
    private function latestUpdate(array $package): string
    {
        $activity = trim((string) ($package['last_scan_activity'] ?? ''));

        if ($activity === '') {
            return 'No courier scan yet';
        }

        $location = trim((string) ($package['last_scan_location'] ?? ''));
        $when = trim((string) ($package['last_scan_at_display'] ?? ''));
        $text = $activity;

        if ($location !== '') {
            $text .= ' · '.$location;
        }

        if ($when !== '') {
            $text .= ' — '.$when;
        }

        return $text;
    }

    private function nonEmpty(string $value, string $fallback): string
    {
        $value = trim($value);

        return $value !== '' ? $value : $fallback;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveShareablePackage(Order $order, Incident $incident, User $actor): ?array
    {
        $hardware = $this->presenter->present($order, $actor, $incident);
        $package = is_array($hardware['package'] ?? null) ? $hardware['package'] : [];

        if (($package['visible'] ?? false) !== true) {
            return null;
        }

        return $package;
    }
}
