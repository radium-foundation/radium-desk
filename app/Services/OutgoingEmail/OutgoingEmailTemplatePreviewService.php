<?php

namespace App\Services\OutgoingEmail;

use App\Data\NotificationMessage;
use App\Enums\NotificationType;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\User;
use App\Services\Notifications\NotificationMailTemplateRegistry;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OutgoingEmailTemplatePreviewService
{
    /**
     * @return list<array{key: string, label: string}>
     */
    public function availableTemplates(?User $actor = null): array
    {
        return [
            ['key' => 'blank', 'label' => 'Blank (free text)'],
            ['key' => NotificationType::RequestSerialNumber->value, 'label' => 'Request serial number'],
            ['key' => NotificationType::CustomerWaitingFollowup->value, 'label' => 'Customer waiting follow-up'],
            ['key' => NotificationType::CallbackSchedule->value, 'label' => 'Callback schedule'],
            ['key' => NotificationType::SupportAppointmentBooked->value, 'label' => 'Support appointment booked'],
            ['key' => NotificationType::ServiceCaseClosed->value, 'label' => 'Service case closed'],
            ['key' => NotificationType::DriverInstallationGuide->value, 'label' => 'Driver installation guide'],
            ['key' => NotificationType::RefundConfirmation->value, 'label' => 'Refund confirmation'],
        ];
    }

    /**
     * Email Inbox: render any canned template using thread sender context when Desk links are missing.
     *
     * @return array{subject: string, body_html: string, template_key: string}
     */
    public function previewForInbox(
        IncomingEmailMessage $message,
        string $templateKey,
        User $actor,
        array $extraVariables = [],
    ): array {
        return $this->renderTemplatePreview($message, $templateKey, $actor, $extraVariables, allowUnlinkedContext: true);
    }

    /**
     * @return array{subject: string, body_html: string, template_key: string}
     */
    public function preview(
        IncomingEmailMessage $message,
        string $templateKey,
        User $actor,
        array $extraVariables = [],
    ): array {
        return $this->renderTemplatePreview($message, $templateKey, $actor, $extraVariables, allowUnlinkedContext: false);
    }

    /**
     * @return array{subject: string, body_html: string, template_key: string}
     */
    private function renderTemplatePreview(
        IncomingEmailMessage $message,
        string $templateKey,
        User $actor,
        array $extraVariables,
        bool $allowUnlinkedContext,
    ): array {
        $templateKey = trim($templateKey);

        if ($templateKey === '' || $templateKey === 'blank') {
            $subject = $this->defaultReplySubject($message);

            return [
                'subject' => $subject,
                'body_html' => '<p></p>',
                'template_key' => 'blank',
            ];
        }

        $type = NotificationType::tryFrom($templateKey);

        if ($type === null) {
            throw new InvalidArgumentException('Unknown reply template: '.$templateKey);
        }

        $linkedIncident = $this->resolveIncident($message);
        $linkedOrder = $this->resolveOrder($message, $linkedIncident);

        if ($linkedIncident === null || $linkedOrder === null) {
            if (! $allowUnlinkedContext) {
                throw new InvalidArgumentException('Template replies require a linked incident and order.');
            }

            if ($linkedOrder === null) {
                $linkedOrder = $this->syntheticOrderFromIncomingEmail($message);
            }

            if ($linkedIncident === null) {
                $linkedIncident = $this->syntheticIncidentFromIncomingEmail($message);
            }

            $extraVariables = array_merge(
                $this->inboxUnlinkedTemplateOverrides($message),
                $extraVariables,
            );
        }

        $incident = $linkedIncident;
        $order = $linkedOrder;

        $registry = app(NotificationMailTemplateRegistry::class);
        $definition = $registry->resolve($type);

        if ($definition === null) {
            throw new InvalidArgumentException('Template is not registered: '.$templateKey);
        }

        $notification = new NotificationMessage(
            type: $type,
            customer: $order,
            incident: $incident,
            variables: $extraVariables,
            actor: $actor,
        );

        $variables = $registry->variablesFor($notification);
        $subject = $registry->subjectFor($type, $notification);
        $bodyHtml = view($definition->view, $variables)->render();

        return [
            'subject' => $subject !== '' ? $subject : $this->defaultReplySubject($message),
            'body_html' => $bodyHtml,
            'template_key' => $type->value,
        ];
    }

    public function defaultReplySubject(IncomingEmailMessage $message): string
    {
        $subject = trim((string) $message->subject);

        if ($subject === '') {
            return 'Re: Your support request';
        }

        if (preg_match('/^re:\s*/i', $subject) === 1) {
            return $subject;
        }

        return 'Re: '.$subject;
    }

    private function resolveIncident(IncomingEmailMessage $message): ?Incident
    {
        $message->loadMissing('incident');

        return $message->incident;
    }

    private function resolveOrder(IncomingEmailMessage $message, ?Incident $incident): ?Order
    {
        $message->loadMissing('order');

        if ($message->order instanceof Order) {
            return $message->order;
        }

        $incident?->loadMissing('order');

        return $incident?->order;
    }

    private function syntheticOrderFromIncomingEmail(IncomingEmailMessage $message): Order
    {
        $order = new Order;
        $order->customer_name = $this->resolveIncomingCustomerName($message);
        $order->customer_email = strtolower(trim((string) $message->from_email));
        $order->order_id = 'Not yet linked';
        $order->serial_number = 'Not available';

        return $order;
    }

    private function syntheticIncidentFromIncomingEmail(IncomingEmailMessage $message): Incident
    {
        $incident = new Incident;
        $incident->reference_no = $this->inboxThreadReference($message);

        return $incident;
    }

    /**
     * @return array<string, scalar>
     */
    private function inboxUnlinkedTemplateOverrides(IncomingEmailMessage $message): array
    {
        $reference = $this->inboxThreadReference($message);
        $customerName = $this->resolveIncomingCustomerName($message);
        $web = self::WEB_PLACEHOLDER_URL;

        return [
            'customer_name' => $customerName,
            'reference' => $reference,
            'booking_url' => $web,
            'support_booking_link' => $web,
            'order_id' => 'Not yet linked',
            'order_number' => 'Not yet linked',
            'case_number' => 'Not yet linked',
            'reference_number' => $reference,
            'model_name' => 'your device',
            'driver_download_link' => $web,
            'refund_amount' => '—',
            'refund_reference' => '—',
            'preferred_date' => 'To be confirmed',
            'preferred_time_slot' => 'To be confirmed',
            'buy_rd_service_url' => $web,
            'buy_device_url' => $web,
            'review_url' => $web,
            'restart_instructions' => '',
            'company_name' => trim((string) config('communication_actions.company_name', 'Radium Box')),
        ];
    }

    private const WEB_PLACEHOLDER_URL = 'https://www.radiumbox.com';

    private function resolveIncomingCustomerName(IncomingEmailMessage $message): string
    {
        $name = trim((string) $message->from_name);
        if ($name !== '') {
            return $name;
        }

        $email = strtolower(trim((string) $message->from_email));
        if ($email !== '' && str_contains($email, '@')) {
            $local = Str::before($email, '@');
            $local = str_replace(['.', '_', '-'], ' ', $local);

            return Str::title(trim($local));
        }

        return 'Customer';
    }

    private function inboxThreadReference(IncomingEmailMessage $message): string
    {
        $subject = trim((string) $message->subject);

        if ($subject !== '') {
            return Str::limit($subject, 80, '…');
        }

        return 'your support request';
    }
}
