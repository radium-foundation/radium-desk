<?php

namespace App\Services\Orders;

use App\Data\Orders\OrderPaymentBreakdown;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Services\RefundCalculationService;
use Illuminate\Validation\ValidationException;

final class OrderPaymentBreakdownResolver
{
    public function __construct(
        private readonly RefundCalculationService $refundCalculations,
        private readonly OrderPaymentTenderResolver $tenders,
    ) {}

    public function resolve(Order $order, ?CommerceOrder $commerce = null): OrderPaymentBreakdown
    {
        $resolved = $this->tenders->resolve($order, $commerce);
        if ($resolved === null) {
            if (($commerce ?? $this->tenders->resolveCommerceOrder($order)) === null) {
                throw ValidationException::withMessages([
                    'commerce_order' => 'Commerce order correlation is required for payment breakdown.',
                ]);
            }

            throw ValidationException::withMessages([
                'order_total' => 'Commerce order value is missing or zero.',
            ]);
        }

        $alreadyRefunded = $this->refundCalculations->alreadyRefundedAmount($order);
        $maximumRefundable = max(0, round($resolved['orderTotal'] - $alreadyRefunded, 2));

        return new OrderPaymentBreakdown(
            orderTotal: $resolved['orderTotal'],
            walletTender: $resolved['walletTender'],
            externalTender: $resolved['externalTender'],
            alreadyRefunded: $alreadyRefunded,
            maximumRefundable: $maximumRefundable,
            splitTender: $resolved['splitTender'],
        );
    }
}
