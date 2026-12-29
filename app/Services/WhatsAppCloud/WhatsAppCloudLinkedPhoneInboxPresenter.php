<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\WhatsAppTemplate;
use App\Models\Order;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Models\WhatsAppTemplateDispatch;
use App\Support\AppDateFormatter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WhatsAppCloudLinkedPhoneInboxPresenter
{
    /**
     * @var array<string, Collection<int, WhatsAppCloudMessage>>
     */
    private array $recentOutboundTemplatesByPrimaryWaId = [];

    /** @var list<string> */
    private const CROSS_PHONE_TEMPLATE_KEYS = [
        'driver_installation_guide',
        'statutory_invoice',
        'order_tracking_update',
    ];

    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly WhatsAppCloudCustomerPhoneMatcher $phoneMatcher,
    ) {}

    /**
     * @return array{
     *     switcher: ?array{
     *         role: string,
     *         label: string,
     *         target_wa_id: string,
     *         target_url: string,
     *         alternates: list<array{wa_id: string, label: string, url: string}>
     *     },
     *     notes: list<array{occurred_at: string, label: string, switch_url: ?string, switch_label: ?string}>
     * }
     */
    public function present(string $waId, ?WhatsAppCloudContact $contact): array
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $linked = $this->resolveLinkedPhones($waId, $contact);

        return [
            'switcher' => $linked['switcher'],
            'notes' => $linked['is_secondary']
                ? $this->crossPhoneTemplateNotes($linked['primary_phone'], $linked['primary_wa_id'], $linked['order_pk'], $linked['order_code'])
                : [],
        ];
    }

    /**
     * @return array{
     *     is_secondary: bool,
     *     primary_phone: ?string,
     *     primary_wa_id: ?string,
     *     order_pk: ?int,
     *     order_code: ?string,
     *     switcher: ?array{
     *         role: string,
     *         label: string,
     *         target_wa_id: string,
     *         target_url: string,
     *         alternates: list<array{wa_id: string, label: string, url: string}>
     *     }
     * }
     */
    private function resolveLinkedPhones(string $waId, ?WhatsAppCloudContact $contact): array
    {
        $empty = [
            'is_secondary' => false,
            'primary_phone' => null,
            'primary_wa_id' => null,
            'order_pk' => null,
            'order_code' => null,
            'switcher' => null,
        ];

        $currentLast10 = $this->last10($waId);
        if ($currentLast10 === '') {
            return $empty;
        }

        $linkedPrimaryPhone = trim((string) ($contact?->linked_customer_phone ?? ''));
        $linkedOrderCode = trim((string) ($contact?->linked_order_id ?? ''));
        $order = $linkedOrderCode !== ''
            ? Order::query()->where('order_id', $linkedOrderCode)->first()
            : null;

        if ($linkedPrimaryPhone === '' && $order !== null) {
            $linkedPrimaryPhone = trim((string) ($order->customer_phone ?? ''));
        }

        $primaryLast10 = $this->last10($linkedPrimaryPhone);
        $isSecondary = $primaryLast10 !== '' && $primaryLast10 !== $currentLast10;

        if ($isSecondary) {
            $primaryWaId = $this->waIdFromPhone($linkedPrimaryPhone);
            if ($primaryWaId === '' || $primaryWaId === $waId) {
                return $empty;
            }

            return [
                'is_secondary' => true,
                'primary_phone' => $linkedPrimaryPhone,
                'primary_wa_id' => $primaryWaId,
                'order_pk' => $order?->id,
                'order_code' => $order?->order_id ?? ($linkedOrderCode !== '' ? $linkedOrderCode : null),
                'switcher' => [
                    'role' => 'primary',
                    'label' => '⇄ Primary: '.$this->displayPhone($primaryWaId, $linkedPrimaryPhone),
                    'target_wa_id' => $primaryWaId,
                    'target_url' => route('whatsapp-cloud.inbox', ['wa_id' => $primaryWaId]),
                    'alternates' => [],
                ],
            ];
        }

        $primaryOrder = $order;
        if ($primaryOrder === null) {
            $primaryOrder = Order::query()
                ->whereIn('customer_phone', $this->phoneMatcher->matchVariants($currentLast10))
                ->orderByDesc('id')
                ->first();
        }

        $orderCodes = $primaryOrder?->order_id !== null && $primaryOrder->order_id !== ''
            ? [(string) $primaryOrder->order_id]
            : [];

        $alternates = $this->alternateContactsForPrimary($waId, $currentLast10, $orderCodes);
        if ($alternates === []) {
            return $empty;
        }

        $first = $alternates[0];

        return [
            'is_secondary' => false,
            'primary_phone' => $currentLast10,
            'primary_wa_id' => $waId,
            'order_pk' => $primaryOrder?->id,
            'order_code' => $primaryOrder?->order_id,
            'switcher' => [
                'role' => 'alt',
                'label' => '⇄ Alt: '.$this->displayPhone($first['wa_id'], $first['phone']),
                'target_wa_id' => $first['wa_id'],
                'target_url' => route('whatsapp-cloud.inbox', ['wa_id' => $first['wa_id']]),
                'alternates' => array_map(fn (array $alt): array => [
                    'wa_id' => $alt['wa_id'],
                    'label' => '⇄ Alt: '.$this->displayPhone($alt['wa_id'], $alt['phone']),
                    'url' => route('whatsapp-cloud.inbox', ['wa_id' => $alt['wa_id']]),
                ], $alternates),
            ],
        ];
    }

    /**
     * @param  list<string>  $orderCodes
     * @return list<array{wa_id: string, phone: string}>
     */
    private function alternateContactsForPrimary(string $primaryWaId, string $primaryLast10, array $orderCodes = []): array
    {
        $variants = $this->phoneMatcher->matchVariants($primaryLast10);

        if ($orderCodes === []) {
            $orderCodes = Order::query()
                ->whereIn('customer_phone', $variants)
                ->orderByDesc('id')
                ->limit(20)
                ->pluck('order_id')
                ->filter()
                ->map(static fn ($code): string => (string) $code)
                ->values()
                ->all();
        }

        $contactsById = [];

        if ($variants !== []) {
            foreach (
                WhatsAppCloudContact::query()
                    ->whereIn('linked_customer_phone', $variants)
                    ->orderByDesc('linked_at')
                    ->orderByDesc('id')
                    ->limit(25)
                    ->get() as $contact
            ) {
                $contactsById[(int) $contact->id] = $contact;
            }
        }

        if ($orderCodes !== []) {
            foreach (
                WhatsAppCloudContact::query()
                    ->whereIn('linked_order_id', $orderCodes)
                    ->orderByDesc('linked_at')
                    ->orderByDesc('id')
                    ->limit(25)
                    ->get() as $contact
            ) {
                $contactsById[(int) $contact->id] = $contact;
            }
        }

        $alternates = [];
        foreach ($contactsById as $contact) {
            $altWaId = $this->phoneNormalizer->normalizeWaId((string) $contact->wa_id);
            if ($altWaId === '' || $altWaId === $primaryWaId) {
                continue;
            }
            if ($this->last10($altWaId) === $primaryLast10) {
                continue;
            }
            $alternates[$altWaId] = [
                'wa_id' => $altWaId,
                'phone' => $this->phoneNormalizer->customerPhoneFromWaId($altWaId),
            ];
        }

        return array_values($alternates);
    }

    /**
     * @return list<array{occurred_at: string, label: string, switch_url: ?string, switch_label: ?string}>
     */
    private function crossPhoneTemplateNotes(
        ?string $primaryPhone,
        ?string $primaryWaId,
        ?int $orderPk,
        ?string $orderCode,
    ): array {
        if ($primaryPhone === null || $primaryWaId === null || $primaryWaId === '') {
            return [];
        }

        $since = now()->subDays(7);
        $phoneVariants = $this->phoneMatcher->matchVariants($primaryPhone);
        $displayPrimary = $this->displayPhone($primaryWaId, $primaryPhone);
        $switchUrl = route('whatsapp-cloud.inbox', ['wa_id' => $primaryWaId]);

        $dispatches = WhatsAppTemplateDispatch::query()
            ->whereIn('template_key', self::CROSS_PHONE_TEMPLATE_KEYS)
            ->where('dispatched_at', '>=', $since)
            ->where(function ($query) use ($orderPk, $phoneVariants): void {
                if ($orderPk !== null) {
                    $query->where('order_id', $orderPk);
                }
                if ($phoneVariants !== []) {
                    $method = $orderPk !== null ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('customer_phone', $phoneVariants);
                }
            })
            ->orderBy('dispatched_at')
            ->get();

        $templateMessagePool = $this->recentOutboundTemplatesForPrimary($primaryWaId, $since);

        $notes = [];
        $seen = [];
        foreach ($dispatches as $dispatch) {
            $templateKey = (string) $dispatch->template_key;
            $at = $dispatch->dispatched_at ?? $dispatch->created_at;
            if (! $at instanceof Carbon) {
                continue;
            }
            $dedupe = $templateKey.'|'.$at->format('Y-m-d H:i');
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;

            $delivery = $this->deliveryStatusForPrimaryTemplate($primaryWaId, $templateKey, $at, $templateMessagePool);
            $notes[] = [
                'occurred_at' => $at->toIso8601String(),
                'label' => $this->noteLabel($templateKey, (string) ($dispatch->template_display_name ?? ''), $displayPrimary, $at, $delivery),
                'switch_url' => $switchUrl,
                'switch_label' => 'Open Primary',
            ];
        }

        if ($notes !== []) {
            return $notes;
        }

        $messages = WhatsAppCloudMessage::query()
            ->where('wa_id', $primaryWaId)
            ->where('direction', 'outbound')
            ->where('message_type', 'template')
            ->where('created_at', '>=', $since)
            ->orderBy('id')
            ->get();

        foreach ($messages as $message) {
            $body = strtolower((string) ($message->body ?? ''));
            $matchedKey = null;
            foreach (self::CROSS_PHONE_TEMPLATE_KEYS as $key) {
                $label = strtolower(str_replace('_', ' ', $key));
                if (str_contains($body, $key) || str_contains($body, $label)) {
                    $matchedKey = $key;
                    break;
                }
            }
            if ($matchedKey === null) {
                continue;
            }
            $at = $message->created_at ?? now();
            $notes[] = [
                'occurred_at' => $at->toIso8601String(),
                'label' => $this->noteLabel(
                    $matchedKey,
                    '',
                    $displayPrimary,
                    $at,
                    $this->humanDeliveryStatus((string) ($message->delivery_status ?? '')),
                ),
                'switch_url' => $switchUrl,
                'switch_label' => 'Open Primary',
            ];
        }

        unset($orderCode);

        return $notes;
    }

    private function deliveryStatusForPrimaryTemplate(
        string $primaryWaId,
        string $templateKey,
        Carbon $at,
        ?Collection $templateMessagePool = null,
    ): string {
        $pool = $templateMessagePool ?? $this->recentOutboundTemplatesForPrimary(
            $primaryWaId,
            $at->copy()->subMinutes(10),
        );

        $windowStart = $at->copy()->subMinutes(10);

        $message = $pool->first(function (WhatsAppCloudMessage $row) use ($templateKey, $windowStart): bool {
            if ($row->created_at !== null && $row->created_at->lt($windowStart)) {
                return false;
            }

            $haystack = strtolower((string) ($row->body ?? '').' '.(string) ($row->message_type ?? ''));

            return str_contains($haystack, $templateKey)
                || str_contains($haystack, str_replace('_', ' ', $templateKey))
                || $row->message_type === 'template';
        });

        return $this->humanDeliveryStatus((string) ($message?->delivery_status ?? ''));
    }

    /**
     * @return Collection<int, WhatsAppCloudMessage>
     */
    private function recentOutboundTemplatesForPrimary(string $primaryWaId, Carbon $since): Collection
    {
        if (! isset($this->recentOutboundTemplatesByPrimaryWaId[$primaryWaId])) {
            $this->recentOutboundTemplatesByPrimaryWaId[$primaryWaId] = WhatsAppCloudMessage::query()
                ->where('wa_id', $primaryWaId)
                ->where('direction', 'outbound')
                ->where('message_type', 'template')
                ->where('created_at', '>=', $since)
                ->orderByDesc('id')
                ->limit(25)
                ->get();
        }

        return $this->recentOutboundTemplatesByPrimaryWaId[$primaryWaId];
    }

    private function noteLabel(
        string $templateKey,
        string $displayName,
        string $displayPrimary,
        Carbon $at,
        string $delivery,
    ): string {
        $name = trim($displayName);
        if ($name === '') {
            $enum = WhatsAppTemplate::tryFrom($templateKey);
            $name = $enum?->purposeLabel() ?? str_replace('_', ' ', $templateKey);
        }

        $when = AppDateFormatter::format($at, 'd M, h:i A') ?? $at->format('d M, h:i A');
        $suffix = $delivery !== '' ? ' · '.$delivery : '';

        return $name.' sent to Primary '.$displayPrimary.' · '.$when.$suffix;
    }

    private function humanDeliveryStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'read' => 'Read',
            'delivered' => 'Delivered',
            'sent' => 'Sent',
            'failed' => 'Failed',
            default => '',
        };
    }

    private function displayPhone(string $waId, ?string $customerPhone): string
    {
        $waDigits = $this->phoneNormalizer->normalizeWaId($waId);
        $localDigits = preg_replace('/\D+/', '', (string) ($customerPhone ?? '')) ?? '';
        if (strlen($waDigits) === 12 && str_starts_with($waDigits, '91')) {
            $indianLocal = substr($waDigits, 2);
            if (strlen($indianLocal) === 10) {
                return '+91 '.substr($indianLocal, 0, 5).' '.substr($indianLocal, 5);
            }
        }
        if ($waDigits !== '') {
            return '+'.$waDigits;
        }
        if (strlen($localDigits) === 10) {
            return '+91 '.substr($localDigits, 0, 5).' '.substr($localDigits, 5);
        }

        return '';
    }

    private function waIdFromPhone(string $phone): string
    {
        $digits = $this->phoneNormalizer->normalizeWaId($phone);
        if (strlen($digits) === 10) {
            return '91'.$digits;
        }

        return $digits;
    }

    private function last10(string $phone): string
    {
        $digits = $this->phoneNormalizer->normalizeWaId($phone);
        if (strlen($digits) < 10) {
            return $digits;
        }

        return substr($digits, -10);
    }
}
