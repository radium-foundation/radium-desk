<?php

namespace App\Services\WhatsAppCloud;

class WhatsAppCloudPhoneNormalizer
{
    public function normalizeWaId(string $waId): string
    {
        return preg_replace('/\D+/', '', $waId) ?? '';
    }

    public function customerPhoneFromWaId(string $waId): string
    {
        $digits = $this->normalizeWaId($waId);

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return substr($digits, 2);
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            return $digits;
        }

        return $digits;
    }

    public function toE164Digits(string $phone): string
    {
        $digits = $this->normalizeWaId($phone);

        if (strlen($digits) === 10) {
            return '91'.$digits;
        }

        return $digits;
    }
}