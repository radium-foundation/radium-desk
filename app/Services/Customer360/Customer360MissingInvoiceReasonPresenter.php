<?php

namespace App\Services\Customer360;

use App\Models\CommerceOrder;
use App\Models\Incident;

class Customer360MissingInvoiceReasonPresenter
{
    /**
     * @param  array<string, mixed>|null  $mintOutbox
     */
    public function forIncident(
        Incident $incident,
        ?CommerceOrder $commerceOrder,
        ?array $mintOutbox,
    ): ?string {
        $incident->loadMissing('order');
        $order = $incident->order;

        if ($order === null) {
            return 'No order is linked to this service case, so no statutory invoice can be shown.';
        }

        $paymentStatus = strtolower(trim((string) ($commerceOrder?->payment_status ?? '')));
        if (in_array($paymentStatus, ['refunded', 'refund', 'cancelled', 'canceled'], true)) {
            return 'Commerce payment is '.$paymentStatus.'; statutory invoice is not expected on this order.';
        }

        if ($commerceOrder !== null && ! (bool) $commerceOrder->invoice_eligible) {
            return 'Commerce order '.$commerceOrder->source_id.' is not invoice-eligible.';
        }

        if (is_array($mintOutbox)) {
            if (filled($mintOutbox['failure_reason'] ?? null)) {
                return 'Statutory invoice mint failed: '.(string) $mintOutbox['failure_reason'];
            }

            if (filled($mintOutbox['empty_summary'] ?? null)) {
                return (string) $mintOutbox['empty_summary'];
            }

            $statusLabel = trim((string) ($mintOutbox['status_label'] ?? ''));
            if ($statusLabel !== '' && $statusLabel !== 'No mint outbox record') {
                return 'No invoice yet — '.$statusLabel.'.';
            }
        }

        if ($commerceOrder !== null) {
            return 'Commerce order '.$commerceOrder->source_id.' ('.$commerceOrder->status->label().') has no statutory invoice linked.';
        }

        return 'No statutory invoice is linked to order '.$order->order_id.'.';
    }
}
