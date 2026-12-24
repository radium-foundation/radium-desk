<?php

namespace App\Services\Upi;

use App\CentralWallet\Application\CentralWalletDeskCustomerEnsurer;
use App\CentralWallet\Application\CentralWalletService;
use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Application\LedgerService;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Models\Order;
use App\Models\UpiPaymentRequest;
use App\Services\Pos\PosRadiumMoneyWalletService;
use App\Services\Wallet\DeskCustomerCentralWalletResolver;
use App\Support\Money\WalletMoney;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class UpiPaymentRequestWalletCreditor
{
    public function __construct(
        private readonly PosRadiumMoneyWalletService $radiumMoney,
        private readonly DeskCustomerCentralWalletResolver $customer360Wallets,
        private readonly CentralWalletService $wallets,
        private readonly CentralWalletDeskCustomerEnsurer $deskCustomers,
        private readonly CustomerIdentitySubjectHasher $hasher,
        private readonly LedgerService $ledger,
    ) {}

    public function idempotencyKey(UpiPaymentRequest $request): string
    {
        return 'upi_payment_request:'.$request->id;
    }

    public function existingCredit(UpiPaymentRequest $request): ?CentralWalletLedgerEntry
    {
        return CentralWalletLedgerEntry::query()
            ->where('source_reference', $this->idempotencyKey($request))
            ->where('entry_type', LedgerEntryType::Credit)
            ->first();
    }

    public function creditVerifiedRequest(UpiPaymentRequest $request): CentralWalletLedgerEntry
    {
        $amount = WalletMoney::normalize((string) $request->amount);
        if ($amount === null || ! WalletMoney::isPositive($amount)) {
            throw ValidationException::withMessages([
                'amount' => 'Verified UPI amount is invalid for wallet credit.',
            ]);
        }

        $existing = $this->existingCredit($request);
        if ($existing !== null) {
            if (bccomp((string) $existing->amount, $amount, 2) !== 0) {
                throw ValidationException::withMessages([
                    'wallet' => 'This UPI request was already credited with a different amount.',
                ]);
            }

            return $existing;
        }

        $walletId = $this->resolveOrProvisionWalletId($request);
        $correlationId = (string) Str::uuid();
        $businessReference = $request->public_ref;
        $descriptionMeta = [
            'upi_payment_request_id' => $request->id,
            'public_ref' => $request->public_ref,
            'utr' => $request->utr,
            'customer_phone' => $request->customer_phone,
            'description' => sprintf(
                'UPI Payment Verified · %s · UTR %s',
                $request->public_ref,
                (string) $request->utr,
            ),
        ];

        if ($request->order_id !== null) {
            $descriptionMeta['order_id'] = $request->order_id;
        }

        try {
            return $this->ledger->appendEntry(
                centralWalletId: $walletId,
                entryType: LedgerEntryType::Credit,
                amount: $amount,
                sourceSystem: PosRadiumMoneyWalletService::SOURCE_SYSTEM,
                correlationId: $correlationId,
                sourceReference: $this->idempotencyKey($request),
                businessReference: $businessReference,
                metadata: $descriptionMeta,
            );
        } catch (UniqueConstraintViolationException) {
            $raced = $this->existingCredit($request);
            if ($raced === null) {
                throw ValidationException::withMessages([
                    'wallet' => 'Wallet credit could not be confirmed. Retry verification.',
                ]);
            }

            return $raced;
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'wallet' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveOrProvisionWalletId(UpiPaymentRequest $request): string
    {
        $resolved = $this->radiumMoney->resolveWallet($request->customer_phone, null);
        if ($resolved !== null) {
            return $resolved['central_wallet_id'];
        }

        $customer360WalletId = $this->resolveCustomer360WalletId($request);
        if ($customer360WalletId !== null) {
            return $customer360WalletId;
        }

        $e164 = $this->phoneE164OrNull($request->customer_phone);
        if ($e164 === null) {
            throw ValidationException::withMessages([
                'wallet' => 'Enter a valid 10-digit customer phone before crediting Radium Money.',
            ]);
        }

        $wallet = $this->wallets->create('upi-verify:'.$request->public_ref);
        $customer = $this->deskCustomers->ensureForWallet($wallet->id);

        try {
            $hash = $this->hasher->hashVerifiedMobileE164($e164);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'wallet' => 'Customer phone could not be used for Radium Money wallet identity.',
            ]);
        }

        try {
            CentralCustomerIdentityCredential::query()->create([
                'desk_customer_id' => $customer->id,
                'credential_type' => CustomerIdentityCredentialType::VerifiedMobile,
                'provider' => 'desk_mobile',
                'subject_hash' => $hash,
                'verified_at' => now(),
                'metadata' => [
                    'source' => 'upi_payment_verify',
                    'public_ref' => $request->public_ref,
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            $resolved = $this->radiumMoney->resolveWallet($request->customer_phone, null);
            if ($resolved !== null) {
                return $resolved['central_wallet_id'];
            }

            throw ValidationException::withMessages([
                'wallet' => 'Could not attach Radium Money wallet to this customer phone.',
            ]);
        }

        $resolved = $this->radiumMoney->resolveWallet($request->customer_phone, null);
        if ($resolved === null) {
            throw ValidationException::withMessages([
                'wallet' => 'Radium Money wallet was created but could not be resolved for this phone.',
            ]);
        }

        return $resolved['central_wallet_id'];
    }

    private function resolveCustomer360WalletId(UpiPaymentRequest $request): ?string
    {
        $walletIds = [];

        if ($request->order_id !== null) {
            $order = Order::query()->find($request->order_id);
            if ($order !== null) {
                $walletIds[] = $this->resolvedCentralWalletId($this->customer360Wallets->forOrder($order));
            }
        }

        foreach ($this->ordersMatchingCustomerPhone($request->customer_phone) as $order) {
            $walletIds[] = $this->resolvedCentralWalletId($this->customer360Wallets->forOrder($order));
        }

        $walletIds = array_values(array_filter(array_unique($walletIds)));

        if (count($walletIds) > 1) {
            throw ValidationException::withMessages([
                'wallet' => 'More than one Radium Money wallet matches this customer phone. Link the UPI request to a single order before crediting.',
            ]);
        }

        return $walletIds[0] ?? null;
    }

    /**
     * @return list<Order>
     */
    private function ordersMatchingCustomerPhone(?string $phone): array
    {
        $digits = $this->phoneLastTenDigits($phone);
        if ($digits === null) {
            return [];
        }

        return Order::query()
            ->where(function ($query) use ($digits) {
                $query->where('customer_phone', 'like', '%'.$digits)
                    ->orWhere('customer_phone', 'like', '+91'.$digits);
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->all();
    }

    /**
     * @param  array{state?: string, central_wallet_id?: string}  $resolution
     */
    private function resolvedCentralWalletId(array $resolution): ?string
    {
        if (($resolution['state'] ?? '') !== 'resolved') {
            return null;
        }

        $walletId = trim((string) ($resolution['central_wallet_id'] ?? ''));

        return $walletId !== '' ? $walletId : null;
    }

    private function phoneLastTenDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (str_starts_with($digits, '91') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) !== 10) {
            return null;
        }

        return $digits;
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
