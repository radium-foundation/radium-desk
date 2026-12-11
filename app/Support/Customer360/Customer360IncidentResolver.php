<?php

namespace App\Support\Customer360;

use App\Models\Incident;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

class Customer360IncidentResolver
{
    public function latestOrderForCustomerEmail(string $email): ?Order
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        return Order::query()
            ->whereRaw('LOWER(TRIM(customer_email)) = ?', [$normalized])
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->first();
    }

    public function incidentForOrderCustomer360(Order $order): ?Incident
    {
        $incident = $order->incidents()->latest('id')->first();
        if ($incident !== null) {
            return $incident;
        }

        $email = strtolower(trim((string) $order->customer_email));
        if ($email === '') {
            return null;
        }

        $fallbackOrder = Order::query()
            ->whereRaw('LOWER(TRIM(customer_email)) = ?', [$email])
            ->whereHas('incidents', static function (Builder $query): void {
                $query->whereNotNull('id');
            })
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->first();

        if ($fallbackOrder === null) {
            return null;
        }

        return $fallbackOrder->incidents()->latest('id')->first();
    }
}