<?php

namespace App\Services\Pos;

use App\CentralWallet\Application\CashfreeCentralCustomerBinder;
use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Application\LedgerService;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Models\InventorySale;
use App\Support\Money\WalletMoney;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PosRadiumMoneyWalletService
{
    public const PAYMENT_METHOD = 'Radium Money';

    public const SOURCE_SYSTEM = 'radium_desk';

    public function __construct(
        private readonly CustomerIdentitySubjectHasher $hasher,
        private readonly LedgerService $ledger,
    ) {}

    public function postedBalance(?string $phone, ?string $email): string
    {
        $resolved = $this->resolveWallet($phone, $email);
        if ($resolved === null) {
            return '0.00';
        }

        return $this->ledger->availableBalance($resolved['central_wallet_id']);
    }

    /**
     * @return array{customer_id: string, central_wallet_id: string}|null
     */
    public function resolveWallet(?string $phone, ?string $email): ?array
    {
        $fromPhone = $this->resolveByPhone($phone);
        if ($fromPhone !== null) {
            return $fromPhone;
        }

        return $this->resolveByEmail($email);
    }

    public function debitForSale(InventorySale $sale, string $amount, ?string $phone, ?string $email): int
    {
        $normalized = WalletMoney::normalize($amount);
        if ($normalized === null || ! WalletMoney::isPositive($normalized)) {
            throw ValidationException::withMessages([
                'wallet_amount' => 'Enter a valid Radium Money amount.',
            ]);
        }

        $saleNo = trim((string) $sale->sale_no);
        if ($saleNo === '') {
            throw ValidationException::withMessages([
                'wallet_amount' => 'POS sale number is required before debiting Radium Money.',
            ]);
        }

        $existing = $this->existingDebit($saleNo);
        if ($existing !== null) {
            $this->assertExistingDebitMatches($existing, $normalized);

            return (int) $existing->id;
        }

        $resolved = $this->resolveWallet($phone, $email);
        if ($resolved === null) {
            throw ValidationException::withMessages([
                'wallet_amount' => 'No Radium Money wallet was found for this customer.',
            ]);
        }

        $live = $this->ledger->availableBalance($resolved['central_wallet_id']);
        if (bccomp($normalized, $live, 2) > 0) {
            throw ValidationException::withMessages([
                'wallet_amount' => 'Radium Money amount cannot exceed the live wallet balance of ₹'.$live.'.',
            ]);
        }

        try {
            $entry = $this->ledger->appendEntry(
                centralWalletId: $resolved['central_wallet_id'],
                entryType: LedgerEntryType::Debit,
                amount: $normalized,
                sourceSystem: self::SOURCE_SYSTEM,
                correlationId: (string) Str::uuid(),
                sourceReference: 'pos_sale:'.$sale->id,
                businessReference: $saleNo,
                metadata: [
                    'pos_sale_id' => (int) $sale->id,
                    'pos_sale_no' => $saleNo,
                    'wallet_tender' => true,
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $raced = $this->existingDebit($saleNo);
            if ($raced === null) {
                throw ValidationException::withMessages([
                    'wallet_amount' => 'Radium Money debit could not be confirmed. Retry the sale.',
                ]);
            }
            $this->assertExistingDebitMatches($raced, $normalized);

            return (int) $raced->id;
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'wallet_amount' => $exception->getMessage() === 'Insufficient available balance.'
                    ? 'Radium Money amount cannot exceed the live wallet balance.'
                    : 'Radium Money could not be debited for this sale.',
            ]);
        }

        return (int) $entry->id;
    }

    public function reverseForSale(InventorySale $sale): void
    {
        $walletAmount = WalletMoney::normalize($sale->wallet_amount ?? 0) ?? '0.00';
        if (! WalletMoney::isPositive($walletAmount)) {
            return;
        }

        $originalId = (int) ($sale->wallet_ledger_entry_id ?? 0);
        $original = $originalId > 0
            ? CentralWalletLedgerEntry::query()->find($originalId)
            : $this->existingDebit((string) $sale->sale_no);

        if ($original === null) {
            throw ValidationException::withMessages([
                'sale' => 'The original Radium Money debit is missing. The sale was not reversed.',
            ]);
        }

        $saleNo = trim((string) $sale->sale_no);
        $existingReversal = CentralWalletLedgerEntry::query()
            ->where('business_reference', $saleNo)
            ->where('entry_type', LedgerEntryType::Reversal)
            ->first();
        if ($existingReversal !== null) {
            return;
        }

        try {
            $this->ledger->appendEntry(
                centralWalletId: (string) $original->central_wallet_id,
                entryType: LedgerEntryType::Reversal,
                amount: WalletMoney::normalize($original->amount) ?? $walletAmount,
                sourceSystem: self::SOURCE_SYSTEM,
                correlationId: (string) Str::uuid(),
                sourceReference: 'pos_sale_reverse:'.$sale->id,
                businessReference: $saleNo,
                originalLedgerEntryId: (int) $original->id,
                metadata: [
                    'pos_sale_id' => (int) $sale->id,
                    'pos_sale_no' => $saleNo,
                    'wallet_tender_reversal' => true,
                ],
            );
        } catch (UniqueConstraintViolationException) {
            return;
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'sale' => 'Radium Money could not be restored for this sale.',
            ]);
        }
    }

    /**
     * @return array{customer_id: string, central_wallet_id: string}|null
     */
    private function resolveByPhone(?string $phone): ?array
    {
        $e164 = $this->phoneE164OrNull($phone);
        if ($e164 === null) {
            return null;
        }

        try {
            $hash = $this->hasher->hashVerifiedMobileE164($e164);
        } catch (InvalidArgumentException) {
            return null;
        }

        $ids = CentralCustomerIdentityCredential::query()
            ->where('credential_type', CustomerIdentityCredentialType::VerifiedMobile)
            ->where('provider', 'desk_mobile')
            ->where('subject_hash', $hash)
            ->whereNotNull('verified_at')
            ->pluck('desk_customer_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        return $this->walletForCustomerIds($ids->all());
    }

    /**
     * @return array{customer_id: string, central_wallet_id: string}|null
     */
    private function resolveByEmail(?string $email): ?array
    {
        $normalized = strtolower(trim((string) $email));
        if ($normalized === '' || ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        try {
            $hash = $this->hasher->hashVerifiedEmail($normalized);
        } catch (InvalidArgumentException) {
            return null;
        }

        $ids = CentralCustomerIdentityCredential::query()
            ->where('credential_type', CustomerIdentityCredentialType::VerifiedEmail)
            ->whereIn('provider', [
                CashfreeCentralCustomerBinder::PROVIDER_DESK_EMAIL,
                CashfreeCentralCustomerBinder::PROVIDER_CASHFREE_ORDER_EMAIL,
            ])
            ->where('subject_hash', $hash)
            ->whereNotNull('verified_at')
            ->pluck('desk_customer_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        return $this->walletForCustomerIds($ids->all());
    }

    /**
     * @param  list<string>  $customerIds
     * @return array{customer_id: string, central_wallet_id: string}|null
     */
    private function walletForCustomerIds(array $customerIds): ?array
    {
        if (count($customerIds) !== 1) {
            return null;
        }

        $customer = CentralCustomer::query()->find($customerIds[0]);
        if ($customer === null || trim((string) $customer->central_wallet_id) === '') {
            return null;
        }

        return [
            'customer_id' => (string) $customer->id,
            'central_wallet_id' => (string) $customer->central_wallet_id,
        ];
    }

    private function existingDebit(string $saleNo): ?CentralWalletLedgerEntry
    {
        return CentralWalletLedgerEntry::query()
            ->where('business_reference', $saleNo)
            ->where('entry_type', LedgerEntryType::Debit)
            ->first();
    }

    private function assertExistingDebitMatches(CentralWalletLedgerEntry $existing, string $amount): void
    {
        $existingAmount = WalletMoney::normalize($existing->amount) ?? (string) $existing->amount;
        if (bccomp($existingAmount, $amount, 2) !== 0) {
            throw ValidationException::withMessages([
                'wallet_amount' => 'A Radium Money debit already exists for this POS sale with a different amount.',
            ]);
        }
    }

    private function phoneE164OrNull(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (str_starts_with($digits, '91') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) !== 10) {
            return null;
        }

        return '+91'.$digits;
    }
}
