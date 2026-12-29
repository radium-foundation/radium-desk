<?php

namespace App\Services\WhatsAppCloud;

use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\WhatsAppCloudContact;

class WhatsAppIraPhoneOwnership
{
    public function __construct(
        private readonly WhatsAppCloudCustomerPhoneMatcher $phoneMatcher,
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly WhatsAppQaCustomerContextResolver $customerContextResolver,
    ) {}

    /**
     * @return list<string>
     */
    public function ownedPhoneVariants(string $waId): array
    {
        $variants = $this->customerContextResolver->phoneVariantsForWaId($waId);
        $contact = WhatsAppCloudContact::query()
            ->where('wa_id', $this->phoneNormalizer->normalizeWaId($waId))
            ->first();

        if ($contact !== null) {
            foreach ([(string) ($contact->linked_customer_phone ?? ''), (string) ($contact->customer_phone ?? '')] as $phone) {
                if (trim($phone) === '') {
                    continue;
                }
                $variants = array_merge($variants, $this->phoneMatcher->matchVariants($phone));
            }

            $linkedOrderId = trim((string) ($contact->linked_order_id ?? ''));
            if ($linkedOrderId !== '') {
                $orderPhone = Order::query()->where('order_id', $linkedOrderId)->value('customer_phone');
                if (is_string($orderPhone) && trim($orderPhone) !== '') {
                    $variants = array_merge($variants, $this->phoneMatcher->matchVariants($orderPhone));
                }
            }
        }

        return array_values(array_unique(array_filter($variants, static fn (string $value): bool => $value !== '')));
    }

    public function senderOwnsDeskOrder(string $waId, Order $order): bool
    {
        $variants = $this->ownedPhoneVariants($waId);
        if ($this->phoneMatches((string) ($order->customer_phone ?? ''), $variants)) {
            return true;
        }

        $contact = WhatsAppCloudContact::query()
            ->where('wa_id', $this->phoneNormalizer->normalizeWaId($waId))
            ->first();

        return $contact !== null
            && strtoupper(trim((string) ($contact->linked_order_id ?? ''))) === strtoupper(trim((string) $order->order_id));
    }

    public function senderOwnsCommerceOrder(string $waId, CommerceOrder $order): bool
    {
        $variants = $this->ownedPhoneVariants($waId);
        if ($this->phoneMatches((string) ($order->customer_phone ?? ''), $variants)) {
            return true;
        }

        $contact = WhatsAppCloudContact::query()
            ->where('wa_id', $this->phoneNormalizer->normalizeWaId($waId))
            ->first();
        if ($contact === null) {
            return false;
        }

        $linked = strtoupper(trim((string) ($contact->linked_order_id ?? '')));
        $sourceId = strtoupper(trim((string) ($order->source_id ?? '')));
        $orderNo = strtoupper(trim((string) ($order->order_no ?? '')));

        return $linked !== '' && ($linked === $sourceId || $linked === $orderNo);
    }

    public function contactIsLinkedCustomer(string $waId): bool
    {
        $contact = WhatsAppCloudContact::query()
            ->where('wa_id', $this->phoneNormalizer->normalizeWaId($waId))
            ->first();

        return $contact !== null && (
            filled($contact->linked_order_id) || filled($contact->linked_customer_phone)
        );
    }

    /**
     * @param  list<string>  $variants
     */
    public function phoneMatches(?string $phone, array $variants): bool
    {
        if ($phone === null || trim($phone) === '' || $variants === []) {
            return false;
        }

        $recordVariants = $this->phoneMatcher->matchVariants($phone);
        foreach ($recordVariants as $candidate) {
            if (in_array($candidate, $variants, true)) {
                return true;
            }
        }

        $recordLast10 = $this->last10($phone);
        if ($recordLast10 === '') {
            return false;
        }

        foreach ($variants as $variant) {
            if ($this->last10($variant) === $recordLast10) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $variants
     * @return list<string>
     */
    public function expandPhoneScope(array $variants): array
    {
        $expanded = $variants;
        foreach ($variants as $variant) {
            $last10 = $this->last10($variant);
            if ($last10 === '') {
                continue;
            }
            $expanded[] = $last10;
            $expanded[] = '91'.$last10;
            $expanded[] = '0'.$last10;
        }

        return array_values(array_unique(array_filter($expanded, static fn (string $value): bool => $value !== '')));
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
