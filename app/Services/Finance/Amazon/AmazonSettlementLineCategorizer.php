<?php

namespace App\Services\Finance\Amazon;

class AmazonSettlementLineCategorizer
{
    /**
     * @param  array<string, mixed>  $row
     */
    public function categorize(array $row): string
    {
        $transactionType = $this->normalize((string) ($row['transaction_type'] ?? $row['transaction-type'] ?? ''));
        $amountType = $this->normalize((string) ($row['amount_type'] ?? $row['amount-type'] ?? ''));
        $amountDescription = $this->normalize((string) ($row['amount_description'] ?? $row['amount-description'] ?? ''));
        $haystack = $transactionType.' '.$amountType.' '.$amountDescription;

        if ($this->isAdvertising($transactionType, $amountType, $amountDescription, $haystack)) {
            return 'ad';
        }

        if ($this->isTaxWithholding($amountType, $amountDescription)) {
            return 'tax_tcs_tds';
        }

        if ($this->isReimbursement($transactionType, $amountDescription, $haystack)) {
            return 'reimbursement';
        }

        if ($this->isRefund($transactionType)) {
            return 'refund';
        }

        if ($this->isFee($amountType, $amountDescription, $haystack)) {
            return 'fee';
        }

        if ($this->isSale($transactionType, $amountType)) {
            return 'sale';
        }

        return 'other';
    }

    private function isAdvertising(string $transactionType, string $amountType, string $amountDescription, string $haystack): bool
    {
        if ($this->contains($haystack, 'cost of advertising')) {
            return true;
        }

        $mentionsAdvertising = $this->contains($haystack, 'advertis');
        $isServiceFee = $this->contains($transactionType, 'servicefee')
            || $this->contains($amountType, 'servicefee')
            || $this->contains($amountDescription, 'servicefee');

        return $mentionsAdvertising && ($isServiceFee || $this->contains($haystack, 'service fee'));
    }

    private function isTaxWithholding(string $amountType, string $amountDescription): bool
    {
        $haystack = $amountType.' '.$amountDescription;

        foreach (['tcs', 'tds', 'taxwithheld', 'marketplacefacilitatortax'] as $needle) {
            if ($this->contains($haystack, $needle)) {
                return true;
            }
        }

        return $this->contains($haystack, 'gst') && $this->contains($haystack, 'withh');
    }

    private function isReimbursement(string $transactionType, string $amountDescription, string $haystack): bool
    {
        foreach ([
            'reversal_reimbursement',
            'warehouse_damage',
            'warehouse_lost',
            'compensated_clawback',
            'reimbursement',
            'safe-t',
            'missing_from_inbound',
        ] as $needle) {
            if ($this->contains($haystack, $needle) || $this->contains($transactionType, $needle) || $this->contains($amountDescription, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isRefund(string $transactionType): bool
    {
        return in_array($transactionType, [
            'refund',
            'chargeback refund',
            'a-to-z guarantee claim',
        ], true);
    }

    private function isFee(string $amountType, string $amountDescription, string $haystack): bool
    {
        foreach ([
            'itemfees',
            'fee',
            'commission',
            'shippingchargeback',
            'fba',
            'easyship',
            'closing',
            'pick',
            'weighthandling',
            'storage',
        ] as $needle) {
            if ($this->contains($amountType, $needle) || $this->contains($haystack, $needle) || $this->contains($amountDescription, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isSale(string $transactionType, string $amountType): bool
    {
        if ($transactionType !== 'order') {
            return false;
        }

        return in_array($amountType, ['itemprice', 'promotion'], true)
            || $this->contains($amountType, 'itemprice')
            || $this->contains($amountType, 'promotion');
    }

    private function normalize(string $value): string
    {
        return strtolower(trim($value));
    }

    private function contains(string $haystack, string $needle): bool
    {
        return $needle !== '' && str_contains($haystack, $needle);
    }
}
