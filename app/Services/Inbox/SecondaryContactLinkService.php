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
use Illuminate\Support\Collection;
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
            ->where('order_id', $normalized)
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

        $orderCode = $this->previewWhatsAppAutoLinkOrderCode((string) $message->wa_id);
        if ($orderCode === null) {
            return false;
        }

        $this->linkWhatsAppContact((string) $message->wa_id, $orderCode, null);

        return true;
    }

    /**
     * Resolve an order code for an unlinked, non-suppressed WhatsApp contact without writing.
     * Uses the current message first, then the last 10 inbound messages (newest first).
     */
    public function previewWhatsAppAutoLinkOrderCode(string $waId): ?string
    {
        $waId = trim($waId);
        if ($waId === '') {
            return null;
        }

        $contact = WhatsAppCloudContact::query()->where('wa_id', $waId)->first();
        if ($contact !== null && filled($contact->linked_order_id)) {
            return null;
        }

        if ($contact?->auto_link_suppressed || $contact?->is_spam) {
            return null;
        }

        $recent = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->where('direction', 'inbound')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'wa_id', 'customer_phone', 'body', 'direction']);

        if ($recent->isEmpty()) {
            return null;
        }

        $latest = $recent->first();
        if ($latest instanceof WhatsAppCloudMessage && $this->whatsappThreadMatchesRegisteredPhone($latest)) {
            return null;
        }

        foreach ($recent as $candidate) {
            if (! $candidate instanceof WhatsAppCloudMessage) {
                continue;
            }

            $orderCode = $this->resolveOrderCodeFromMessageText((string) ($candidate->body ?? ''), $waId);
            if ($orderCode !== null) {
                return $orderCode;
            }
        }

        return null;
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
     * Desk list metadata (customer name + reference) for many secondary-linked contacts in constant queries.
     *
     * @param  Collection<string, WhatsAppCloudContact>  $contactsByWaId
     * @return array<string, array{customer_name: ?string, reference: ?string}>
     */
    public function batchDeskListMetaForWhatsAppContacts(Collection $contactsByWaId): array
    {
        if ($contactsByWaId->isEmpty()) {
            return [];
        }

        $normalizedOrderIds = $contactsByWaId
            ->map(static fn (WhatsAppCloudContact $contact): string => strtoupper(trim((string) $contact->linked_order_id)))
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();

        /** @var Collection<string, Order> $ordersByNormalizedId */
        $ordersByNormalizedId = $normalizedOrderIds === []
            ? collect()
            : Order::query()
                ->whereIn('order_id', $normalizedOrderIds)
                ->get(['id', 'order_id', 'customer_name'])
                ->keyBy(static fn (Order $order): string => strtoupper((string) $order->order_id));

        $incidentIds = $contactsByWaId
            ->pluck('linked_incident_id')
            ->filter(static fn ($id): bool => $id !== null)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        /** @var Collection<int, Incident> $incidentsById */
        $incidentsById = $incidentIds === []
            ? collect()
            : Incident::query()
                ->with('order:id,order_id,customer_name')
                ->whereIn('id', $incidentIds)
                ->get()
                ->keyBy('id');

        $result = [];
        foreach ($contactsByWaId as $waId => $contact) {
            $linkedOrderId = (string) $contact->linked_order_id;
            $normalized = strtoupper(trim($linkedOrderId));
            $order = $normalized !== '' ? $ordersByNormalizedId->get($normalized) : null;

            $incident = $contact->linked_incident_id !== null
                ? $incidentsById->get((int) $contact->linked_incident_id)
                : null;
            if ($order === null && $incident?->order !== null) {
                $order = $incident->order;
            }

            if ($order === null) {
                $result[$waId] = [
                    'customer_name' => null,
                    'reference' => $linkedOrderId,
                ];

                continue;
            }

            $result[$waId] = [
                'customer_name' => $order->customer_name,
                'reference' => $order->order_id,
            ];
        }

        return $result;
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
            ->where('order_id', strtoupper(trim($linkedOrderId)))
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
        $codes = $this->distinctOrderCodes($text);
        if (count($codes) !== 1) {
            return null;
        }

        $resolved = $this->resolveOrderByCode($codes[0]);

        return $resolved !== null ? $resolved['order_id'] : null;
    }

    /**
     * Order code wins. A message that mentions more than one order code is ambiguous.
     * Otherwise fall back to one unique Indian phone, then one unambiguous device serial.
     */
    private function resolveOrderCodeFromMessageText(string $text, string $waId): ?string
    {
        $codes = $this->distinctOrderCodes($text);
        if (count($codes) > 1) {
            return null;
        }

        if (count($codes) === 1) {
            $resolved = $this->resolveOrderByCode($codes[0]);
            if ($resolved !== null) {
                return $resolved['order_id'];
            }
        }

        $phoneMatch = $this->matchUniquePhoneOrder($text, $waId);
        if ($phoneMatch['ambiguous']) {
            return null;
        }

        if ($phoneMatch['order_id'] !== null) {
            return $phoneMatch['order_id'];
        }

        return $this->matchUnambiguousSerialOrderCode($text);
    }

    /**
     * @return list<string>
     */
    private function distinctOrderCodes(string $text): array
    {
        if ($text === '' || preg_match_all('/\b(RDS|RBP|RB|RD)\d{3,}\b/i', $text, $matches) < 1) {
            return [];
        }

        $unique = [];
        foreach ($matches[0] as $code) {
            $unique[strtoupper((string) $code)] = true;
        }

        return array_keys($unique);
    }

    /**
     * @return array{ambiguous: bool, order_id: ?string}
     */
    private function matchUniquePhoneOrder(string $text, string $waId): array
    {
        $none = ['ambiguous' => false, 'order_id' => null];
        $phones = $this->extractIndianPhoneCandidates($text, $waId);
        if ($phones === []) {
            return $none;
        }

        $matched = [];
        foreach ($phones as $phone) {
            $variants = $this->phoneMatcher->matchVariants($phone);
            if ($variants === []) {
                continue;
            }

            $order = Order::query()
                ->whereIn('customer_phone', $variants)
                ->orderByDesc('id')
                ->first();

            if ($order !== null) {
                $matched[$phone] = (string) $order->order_id;
            }
        }

        if (count($matched) > 1) {
            return ['ambiguous' => true, 'order_id' => null];
        }

        if (count($matched) === 1) {
            return ['ambiguous' => false, 'order_id' => array_values($matched)[0]];
        }

        return $none;
    }

    /**
     * @return list<string>
     */
    private function extractIndianPhoneCandidates(string $text, string $waId): array
    {
        if ($text === '') {
            return [];
        }

        $own = $this->phoneMatcher->matchVariants($waId);
        $ownLocal = substr(preg_replace('/\D+/', '', $waId) ?? '', -10);

        $found = [];
        $patterns = [
            '/(?<!\d)\+?91[\s\-]*([6-9](?:[\s\-]*\d){9})(?!\d)/',
            '/(?<!\d)([6-9](?:[\s\-]*\d){9})(?!\d)/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches) < 1) {
                continue;
            }

            foreach ($matches[1] as $raw) {
                $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
                if (strlen($digits) !== 10) {
                    continue;
                }

                if ($digits === $ownLocal || in_array($digits, $own, true) || in_array('91'.$digits, $own, true)) {
                    continue;
                }

                $found[$digits] = true;
            }
        }

        return array_keys($found);
    }

    private function matchUnambiguousSerialOrderCode(string $text): ?string
    {
        $candidates = $this->extractSerialCandidates($text);
        if ($candidates === []) {
            return null;
        }

        $orders = Order::query()
            ->where(function ($query) use ($candidates): void {
                foreach ($candidates as $candidate) {
                    $query->orWhereRaw('UPPER(TRIM(serial_number)) = ?', [$candidate]);
                }
            })
            ->orderByDesc('id')
            ->get();

        if ($orders->isEmpty()) {
            return null;
        }

        $matchedSerials = $orders
            ->map(static fn (Order $order): string => strtoupper(trim((string) $order->serial_number)))
            ->unique()
            ->values();

        if ($matchedSerials->count() !== 1) {
            return null;
        }

        $serial = (string) $matchedSerials->first();
        $matchedOrders = $orders
            ->filter(static fn (Order $order): bool => strtoupper(trim((string) $order->serial_number)) === $serial)
            ->values();

        if ($matchedOrders->count() === 1) {
            return (string) $matchedOrders->first()->order_id;
        }

        $identities = $matchedOrders
            ->map(fn (Order $order): string => $this->orderCustomerIdentity($order))
            ->unique()
            ->values();

        if ($identities->count() === 1 && $identities->first() !== '') {
            return (string) $matchedOrders->first()->order_id;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractSerialCandidates(string $text): array
    {
        if ($text === '' || preg_match_all('/\b[A-Za-z0-9][A-Za-z0-9\-]{5,40}\b/', $text, $matches) < 1) {
            return [];
        }

        $candidates = [];
        foreach ($matches[0] as $token) {
            $normalized = strtoupper(trim((string) $token));
            if ($normalized === '' || preg_match('/^(RDS|RBP|RB|RD)\d{3,}$/', $normalized) === 1) {
                continue;
            }

            if (preg_match('/^[6-9]\d{9}$/', $normalized) === 1) {
                continue;
            }

            $candidates[$normalized] = true;
            if (count($candidates) >= 20) {
                break;
            }
        }

        return array_keys($candidates);
    }

    private function orderCustomerIdentity(Order $order): string
    {
        $phone = trim((string) ($order->customer_phone ?? ''));
        if ($phone !== '') {
            $variants = $this->phoneMatcher->matchVariants($phone);

            return 'phone:'.($variants[0] ?? $phone);
        }

        $email = strtolower(trim((string) ($order->customer_email ?? '')));
        if ($email !== '') {
            return 'email:'.$email;
        }

        return '';
    }
}
