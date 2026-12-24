<?php

namespace App\Services\Upi;

final class UpiWhatsappCaption
{
    public static function forPayment(string $amount, string $vpa, string $publicRef): string
    {
        $amountLabel = 'Rs '.number_format((float) $amount, 2, '.', '');

        return implode("\n", [
            'Radium · Phil Technologies',
            'Amount: '.$amountLabel,
            'UPI ID: '.$vpa,
            'Reference: '.$publicRef,
        ]);
    }
}
