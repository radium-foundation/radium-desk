<?php

namespace App\Services;

use App\Data\CustomerCorrectionData;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\CustomerDataCorrection;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\StatutoryInvoice\BuyerGstin;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerCorrectionService
{
    /**
     * @var list<string>
     */
    private const ORDER_FIELDS = [
        'customer_name',
        'customer_phone',
        'customer_email',
    ];

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly OrderIdentityProtectionService $identityProtection,
    ) {}

    public function apply(Order $order, CustomerCorrectionData $data, User $actor): Order
    {
        $commerceOrder = $this->linkedCommerceOrder($order);
        $invoiceIssued = $commerceOrder !== null && $this->hasIssuedStatutoryInvoice($commerceOrder);
        $changes = $this->buildChanges($order, $data, $commerceOrder);
        $gstinChanged = $data->buyerGstinProvided && array_key_exists('buyer_gstin', $changes);

        if ($gstinChanged && $commerceOrder === null) {
            throw ValidationException::withMessages([
                'buyer_gstin' => 'No commerce order linked to update GSTIN.',
            ]);
        }

        if ($gstinChanged && $invoiceIssued) {
            throw ValidationException::withMessages([
                'buyer_gstin' => 'Buyer GSTIN cannot be changed after a statutory invoice has been issued.',
            ]);
        }

        if ($data->buyerGstinProvided && $data->buyerGstin !== null && ! BuyerGstin::isValidStrict($data->buyerGstin)) {
            throw ValidationException::withMessages([
                'buyer_gstin' => 'Enter a valid 15-character GSTIN with a valid check digit, or clear GSTIN to treat as B2C.',
            ]);
        }

        if ($changes === []) {
            throw ValidationException::withMessages([
                'customer_name' => 'No customer fields were changed.',
            ]);
        }

        return DB::transaction(function () use ($order, $data, $actor, $changes, $commerceOrder): Order {
            $lockedCommerce = $commerceOrder === null
                ? null
                : CommerceOrder::query()->whereKey($commerceOrder->id)->lockForUpdate()->first();
            $invoiceIssued = $lockedCommerce !== null && $this->hasIssuedStatutoryInvoice($lockedCommerce);

            if (array_key_exists('buyer_gstin', $changes) && $lockedCommerce === null) {
                throw ValidationException::withMessages([
                    'buyer_gstin' => 'No commerce order linked to update GSTIN.',
                ]);
            }

            if (array_key_exists('buyer_gstin', $changes) && $invoiceIssued) {
                throw ValidationException::withMessages([
                    'buyer_gstin' => 'Buyer GSTIN cannot be changed after a statutory invoice has been issued.',
                ]);
            }

            $correction = CustomerDataCorrection::query()->create([
                'order_id' => $order->id,
                'corrected_by' => $actor->id,
                'status' => 'applied',
                'reason' => $data->reason,
            ]);

            $oldValues = [];
            $newValues = [];
            $orderUpdates = [];

            foreach ($changes as $fieldName => $change) {
                $correction->items()->create([
                    'field_name' => $fieldName,
                    'old_value' => $change['old'],
                    'new_value' => $change['new'],
                ]);

                $oldValues[$fieldName] = $change['old'];
                $newValues[$fieldName] = $change['new'];

                if (in_array($fieldName, self::ORDER_FIELDS, true)) {
                    $orderUpdates[$fieldName] = $change['new'];
                }
            }

            if ($orderUpdates !== []) {
                $order->update([
                    ...$orderUpdates,
                    ...$this->identityProtection->lockAttributesForFields($order, array_keys($orderUpdates), $actor),
                    'updated_by' => $actor->id,
                ]);
            }

            if ($lockedCommerce !== null) {
                $commerceUpdates = [];

                if (array_key_exists('buyer_gstin', $changes)) {
                    $commerceUpdates['buyer_gstin'] = $changes['buyer_gstin']['new'];
                }

                if (! $invoiceIssued) {
                    foreach (['customer_name', 'customer_phone'] as $field) {
                        if (array_key_exists($field, $changes)) {
                            $commerceUpdates[$field] = $changes[$field]['new'];
                        }
                    }
                }

                if ($commerceUpdates !== []) {
                    $lockedCommerce->update($commerceUpdates);
                }
            }

            $freshOrder = $order->fresh();

            $this->auditLogService->log(
                userId: $actor->id,
                event: 'customer.details.corrected',
                auditable: $freshOrder,
                oldValues: $oldValues,
                newValues: $newValues,
            );

            return $freshOrder;
        });
    }

    /**
     * @return array<string, array{old: ?string, new: ?string}>
     */
    private function buildChanges(Order $order, CustomerCorrectionData $data, ?CommerceOrder $commerceOrder): array
    {
        $fieldMap = [
            'customer_name' => $data->customerName,
            'customer_phone' => $data->customerPhone,
            'customer_email' => $data->customerEmail,
        ];

        $changes = [];

        foreach ($fieldMap as $fieldName => $newValue) {
            if ($order->{$fieldName} === $newValue) {
                continue;
            }

            $changes[$fieldName] = [
                'old' => $order->{$fieldName},
                'new' => $newValue,
            ];
        }

        if ($data->buyerGstinProvided) {
            $oldGstin = $commerceOrder !== null
                ? BuyerGstin::normalize($commerceOrder->buyer_gstin)
                : null;

            if ($oldGstin !== $data->buyerGstin) {
                $changes['buyer_gstin'] = [
                    'old' => $oldGstin,
                    'new' => $data->buyerGstin,
                ];
            }
        }

        return $changes;
    }

    private function linkedCommerceOrder(Order $order): ?CommerceOrder
    {
        return CommerceOrder::query()
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id);

                if (filled($order->order_id)) {
                    $query->orWhere('source_id', $order->order_id);
                }
            })
            ->orderByRaw('case when support_order_id = ? then 0 else 1 end', [$order->id])
            ->first();
    }

    private function hasIssuedStatutoryInvoice(CommerceOrder $commerceOrder): bool
    {
        if ($commerceOrder->statutory_invoice_id !== null) {
            return true;
        }

        return StatutoryInvoice::query()
            ->where('channel', $commerceOrder->channel)
            ->where('source_type', StatutoryInvoiceSourceType::CommerceOrder->value)
            ->where('source_id', $commerceOrder->source_id)
            ->exists();
    }
}
