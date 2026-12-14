<?php

namespace App\Services\Inbox;

use App\Models\EmailContactLink;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Support\Customer360\Customer360IncidentResolver;
use Illuminate\Validation\ValidationException;

class SecondaryContactLinkService
{
    public function __construct(
        private readonly Customer360IncidentResolver $customer360IncidentResolver,
        private readonly WhatsAppCloudCustomerPhoneMatcher $phoneMatcher,
    ) {}

    /**
     * @return array{
     *     order_id: string,
     *     order_pk: int,
     *     customer_phone: ?string,
     *     customer_email: ?string,
     *     incident_id: ?int,
     *     customer_name: ?string,
     * }|null
     */
    public function resolveOrderByCode(string $orderCode): ?array
    {
        $normalized = strtoupper(trim($orderCode));
        if ($normalized === '') {
            return null;
        }

        $order = Order::query()
            ->whereRaw('UPPER(TRIM(order_id)) = ?', [$normalized])
            ->first();

        if ($order === null) {
            return null;
        }

        $incident = $this->customer360IncidentResolver->incidentForOrderCustomer360($order);

        return [
            'order_id' => (string) $order->order_id,
            'order_pk' => (int) $order->id,
            'customer_phone' => $order->customer_phone,
            'customer_email' => $order->customer_email,
            'incident_id' => $incident?->id,
            'customer_name' => $order->customer_name,
        ];
    }

    public function linkWhatsAppContact(string $waId, string $orderCode, ?int $userId = null): WhatsAppCloudContact
    {
        $resolved = $this->resolveOrderByCode($orderCode);
        if ($resolved === null) {
            throw ValidationException::withMessages([
                'order_code' => 'No order matches that Order ID.',
            ]);
        }

        $waId = trim($waId);
        $customerPhone = trim((string) (WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->orderByDesc('id')
            ->value('customer_phone') ?? ''));

        return WhatsAppCloudContact::query()->updateOrCreate(
            ['wa_id' => $waId],
            [
                'customer_phone' => $customerPhone !== '' ? $customerPhone : $waId,
                'linked_order_id' => $resolved['order_id'],
                'linked_customer_phone' => $resolved['customer_phone'],
                'linked_incident_id' => $resolved['incident_id'],
                'linked_by_user_id' => $userId,
                'linked_at' => now(),
                'auto_link_suppressed' => false,
            ],
        );
    }

    public function unlinkWhatsAppContact(string $waId, int $userId): WhatsAppCloudContact
    {
        $contact = WhatsAppCloudContact::query()->firstOrCreate(
            ['wa_id' => trim($waId)],
            [
                'customer_phone' => trim($waId),
                'is_spam' => false,
            ],
        );

        $contact->forceFill([
            'linked_order_id' => null,
            'linked_customer_phone' => null,
            'linked_incident_id' => null,
            'linked_by_user_id' => $userId,
            'linked_at' => null,
            'auto_link_suppressed' => true,
        ])->save();

        return $contact;
    }

    public function tryAutoLinkWhatsAppFromMessage(WhatsAppCloudMessage $message): bool
    {
        if ($message->direction !== 'inbound') {
            return false;
        }

        $waId = (string) $message->wa_id;
        $contact = WhatsAppCloudContact::query()->where('wa_id', $waId)->first();

        if ($contact !== null && filled($contact->linked_order_id)) {
            return false;
        }

        if ($contact?->auto_link_suppressed) {
            return false;
        }

        if ($this->whatsappThreadMatchesRegisteredPhone($message)) {
            return false;
        }

        $orderCode = $this->extractUniqueResolvableOrderCode((string) ($message->body ?? ''));
        if ($orderCode === null) {
            return false;
        }

        $this->linkWhatsAppContact($waId, $orderCode, null);

        return true;
    }

    public function linkEmailContact(string $senderEmail, string $orderCode, ?int $userId = null): EmailContactLink
    {
        $resolved = $this->resolveOrderByCode($orderCode);
        if ($resolved === null) {
            throw ValidationException::withMessages([
                'order_code' => 'No order matches that Order ID.',
            ]);
        }

        $senderEmail = strtolower(trim($senderEmail));
        if ($senderEmail === '') {
            throw ValidationException::withMessages([
                'sender_email' => 'Sender email is required.',
            ]);
        }

        return EmailContactLink::query()->updateOrCreate(
            ['sender_email' => $senderEmail],
            [
                'linked_order_id' => $resolved['order_id'],
                'linked_customer_email' => $resolved['customer_email'],
                'linked_customer_phone' => $resolved['customer_phone'],
                'linked_incident_id' => $resolved['incident_id'],
                'linked_by_user_id' => $userId,
                'linked_at' => now(),
                'auto_link_suppressed' => false,
            ],
        );
    }

    public function unlinkEmailContact(string $senderEmail, int $userId): EmailContactLink
    {
        $senderEmail = strtolower(trim($senderEmail));

        return EmailContactLink::query()->updateOrCreate(
            ['sender_email' => $senderEmail],
            [
                'linked_order_id' => null,
                'linked_customer_email' => null,
                'linked_customer_phone' => null,
                'linked_incident_id' => null,
                'linked_by_user_id' => $userId,
                'linked_at' => null,
                'auto_link_suppressed' => true,
            ],
        );
    }

    public function tryAutoLinkEmailFromMessage(IncomingEmailMessage $message): bool
    {
        $senderEmail = strtolower(trim((string) $message->from_email));
        if ($senderEmail === '') {
            return false;
        }

        $existing = EmailContactLink::query()->where('sender_email', $senderEmail)->first();
        if ($existing !== null && filled($existing->linked_order_id)) {
            return false;
        }

        if ($existing?->auto_link_suppressed) {
            return false;
        }

        if ($this->emailSenderMatchesRegisteredCustomer($senderEmail, $message)) {
            return false;
        }

        $haystack = trim((string) $message->subject).' '.trim((string) ($message->preview ?? ''));
        $orderCode = $this->extractUniqueResolvableOrderCode($haystack);
        if ($orderCode === null) {
            return false;
        }

        $this->linkEmailContact($senderEmail, $orderCode, null);

        return true;
    }

    /**
     * @return array{
     *     customer_360_url: ?string,
     *     incident_id: ?int,
     *     order_id: ?string,
     *     order_pk: ?int,
     *     customer_name: ?string,
     *     customer_phone: ?string,
     * }|null
     */
    public function deskContextFromWhatsAppContact(?WhatsAppCloudContact $contact): ?array
    {
        if ($contact === null || ! filled($contact->linked_order_id)) {
            return null;
        }

        return $this->deskContextFromLinkFields(
            (string) $contact->linked_order_id,
            $contact->linked_incident_id !== null ? (int) $contact->linked_incident_id : null,
        );
    }

    /**
     * @return array{
     *     customer_360_url: ?string,
     *     incident_id: ?int,
     *     order_id: ?string,
     *     order_pk: ?int,
     *     customer_name: ?string,
     *     customer_phone: ?string,
     * }|null
     */
    public function deskContextFromEmailContact(?EmailContactLink $link): ?array
    {
        if ($link === null || ! filled($link->linked_order_id)) {
            return null;
        }

        return $this->deskContextFromLinkFields(
            (string) $link->linked_order_id,
            $link->linked_incident_id !== null ? (int) $link->linked_incident_id : null,
        );
    }

    /**
     * @return array{
     *     customer_360_url: ?string,
     *     incident_id: ?int,
     *     order_id: ?string,
     *     order_pk: ?int,
     *     customer_name: ?string,
     *     customer_phone: ?string,
     * }
     */
    private function deskContextFromLinkFields(string $linkedOrderId, ?int $linkedIncidentId): array
    {
        $order = Order::query()
            ->whereRaw('UPPER(TRIM(order_id)) = ?', [strtoupper(trim($linkedOrderId))])
            ->first();

        $incident = $linkedIncidentId !== null
            ? Incident::query()->with('order')->find($linkedIncidentId)
            : null;

        if ($incident?->order !== null) {
            $order = $incident->order;
        }

        if ($order === null) {
            return [
                'customer_360_url' => null,
                'incident_id' => $linkedIncidentId,
                'order_id' => $linkedOrderId,
                'order_pk' => null,
                'customer_name' => null,
                'customer_phone' => null,
            ];
        }

        if ($incident === null) {
            $incident = $this->customer360IncidentResolver->incidentForOrderCustomer360($order);
        }

        if ($incident !== null) {
            return [
                'customer_360_url' => route('dashboard.service-cases.customer-360', $incident),
                'incident_id' => $incident->id,
                'order_id' => $order->order_id,
                'order_pk' => $order->id,
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
            ];
        }

        return [
            'customer_360_url' => route('dashboard.orders.customer-360', $order),
            'incident_id' => null,
            'order_id' => $order->order_id,
            'order_pk' => $order->id,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
        ];
    }

    private function whatsappThreadMatchesRegisteredPhone(WhatsAppCloudMessage $message): bool
    {
        $phone = trim((string) ($message->customer_phone ?? ''));
        if ($phone === '') {
            $phone = (string) $message->wa_id;
        }

        $variants = $this->phoneMatcher->matchVariants($phone);
        if ($variants === []) {
            return false;
        }

        return Order::query()->whereIn('customer_phone', $variants)->exists();
    }

    private function emailSenderMatchesRegisteredCustomer(string $senderEmail, IncomingEmailMessage $message): bool
    {
        if ($message->order_id !== null || $message->incident_id !== null) {
            return true;
        }

        return $this->customer360IncidentResolver->latestOrderForCustomerEmail($senderEmail) !== null;
    }

    private function extractUniqueResolvableOrderCode(string $text): ?string
    {
        if ($text === '') {
            return null;
        }

        if (preg_match_all('/\b(RDS|RBP|RB)\d{3,}\b/i', $text, $matches) < 1) {
            return null;
        }

        $rawCodes = $matches[0];
        $unique = [];
        foreach ($rawCodes as $code) {
            $unique[strtoupper((string) $code)] = true;
        }

        if (count($unique) !== 1) {
            return null;
        }

        $code = array_key_first($unique);
        $resolved = $this->resolveOrderByCode((string) $code);

        return $resolved !== null ? $resolved['order_id'] : null;
    }
}