<?php

namespace App\Services\Customer360;

use App\Mail\HardwareTrackingUpdateMail;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Notifications\NotificationCustomerContactResolver;
use App\Services\Notifications\NotificationMailSender;
use App\Support\HardwareFulfilment\HardwareFulfilmentAccess;
use App\Support\HardwareFulfilment\HardwareFulfilmentCustomer360Presenter;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class Customer360HardwareTrackingShareService
{
    public function __construct(
        private readonly NotificationCustomerContactResolver $contacts,
        private readonly NotificationMailSender $mailSender,
        private readonly HardwareTrackingShareAuditTrail $auditTrail,
        private readonly HardwareFulfilmentCustomer360Presenter $presenter,
    ) {}

    /**
     * @return array{success: bool, message: string}
     */
    public function email(Incident $incident, User $actor): array
    {
        if (! HardwareFulfilmentAccess::allowsCustomer360AdminFulfilmentControls($actor)) {
            throw ValidationException::withMessages([
                'hardware' => 'You are not authorized to email hardware tracking updates.',
            ]);
        }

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
