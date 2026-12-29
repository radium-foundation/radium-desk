<?php

namespace App\Services\Upi;

use App\Enums\UpiPaymentRequestStatus;
use App\Models\FinanceBankAccount;
use App\Models\UpiPaymentRequest;
use App\Models\User;
use App\Services\Pos\PosUpiVerificationService;
use App\Support\Pos\PosUpiUriBuilder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class UpiPaymentRequestService
{
    public function __construct(
        private readonly PosUpiUriBuilder $uris,
        private readonly UpiQrCardRenderer $qrCards,
        private readonly UpiWhatsappQrDeliveryService $whatsappDelivery,
        private readonly UpiPaymentRequestWalletCreditor $walletCreditor,
    ) {}

    /**
     * @return array<int, array{id: int, label: string, vpa: string|null}>
     */
    public function receivingAccountsPayload(): array
    {
        return $this->enabledReceivingAccounts()
            ->values()
            ->map(function (FinanceBankAccount $account, int $index): array {
                $bankName = trim((string) $account->bank_name);
                $vpa = trim((string) ($account->upiProfile?->vpa ?? ''));
                $payeeName = trim((string) ($account->upiProfile?->payee_name ?? ''));
                if ($payeeName === '') {
                    $payeeName = trim((string) $account->account_name);
                }

                if ($vpa !== '') {
                    $label = $bankName.' · '.$vpa;
                } else {
                    $label = $bankName.($payeeName !== '' ? ' · '.$payeeName : '');
                }

                if ($index === 0) {
                    $label .= ' (Primary)';
                }

                return [
                    'id' => $account->id,
                    'label' => $label,
                    'short_label' => self::shortBankLabel($bankName),
                    'vpa' => $account->upiProfile?->vpa,
                ];
            })
            ->all();
    }

    /**
     * @return Collection<int, FinanceBankAccount>
     */
    public function enabledReceivingAccounts(): \Illuminate\Support\Collection
    {
        return FinanceBankAccount::query()
            ->where('is_active', true)
            ->whereHas('upiProfile', fn ($query) => $query->where('is_enabled', true))
            ->with('upiProfile')
            ->receivingOrdered()
            ->get();
    }

    public function defaultReceivingAccount(): ?FinanceBankAccount
    {
        return $this->enabledReceivingAccounts()->first();
    }

    public static function shortBankLabel(string $bankName): string
    {
        $trimmed = trim($bankName);
        if ($trimmed === '') {
            return 'Bank';
        }

        $firstWord = strtok($trimmed, " \t");

        return is_string($firstWord) && $firstWord !== '' ? $firstWord : $trimmed;
    }

    public function createRequest(
        User $actor,
        string $customerName,
        string $customerPhone,
        float|string $amount,
        ?int $financeBankAccountId = null,
        ?int $orderId = null,
        ?string $note = null,
    ): UpiPaymentRequest {
        $customerName = trim($customerName);
        $customerPhone = preg_replace('/\s+/', '', trim($customerPhone)) ?? '';
        $amountFloat = round((float) $amount, 2);

        if ($customerName === '' || $customerPhone === '') {
            throw ValidationException::withMessages([
                'customer_phone' => 'Customer name and phone are required.',
            ]);
        }

        if ($amountFloat < 0.01) {
            throw ValidationException::withMessages([
                'amount' => 'Enter a positive amount.',
            ]);
        }

        $amountFormatted = PosUpiUriBuilder::formatAmount($amountFloat);

        $accountQuery = FinanceBankAccount::query()
            ->with('upiProfile')
            ->where('is_active', true);

        if ($financeBankAccountId !== null) {
            $accountQuery->whereKey($financeBankAccountId);
        }

        $account = $accountQuery
            ->whereHas('upiProfile', fn ($query) => $query->where('is_enabled', true))
            ->receivingOrdered()
            ->first();

        if ($account === null || $account->upiProfile === null || ! $account->upiProfile->is_enabled) {
            throw ValidationException::withMessages([
                'finance_bank_account_id' => 'Select an active UPI receiving account.',
            ]);
        }

        $profile = $account->upiProfile;
        $minutes = (int) config('pos.upi_intent_expires_minutes', 60);

        return DB::transaction(function () use (
            $actor,
            $customerName,
            $customerPhone,
            $amountFormatted,
            $account,
            $profile,
            $orderId,
            $note,
            $minutes,
        ): UpiPaymentRequest {
            $tr = 'RD'.strtoupper(bin2hex(random_bytes(8)));
            $uri = $this->uris->build($profile->vpa, $profile->payee_name, $amountFormatted, $tr);

            $request = UpiPaymentRequest::query()->create([
                'public_ref' => 'UPI-TMP-'.strtoupper(bin2hex(random_bytes(6))),
                'tr' => $tr,
                'status' => UpiPaymentRequestStatus::Pending,
                'finance_bank_account_id' => $account->id,
                'upi_profile_id' => $profile->id,
                'vpa_snapshot' => $profile->vpa,
                'payee_name_snapshot' => $profile->payee_name,
                'amount' => $amountFormatted,
                'currency' => 'INR',
                'upi_uri' => $uri,
                'order_id' => $orderId,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'created_by' => $actor->id,
                'expires_at' => $minutes > 0 ? now()->addMinutes($minutes) : null,
            ]);

            $suffix = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $request->update([
                'public_ref' => sprintf('UPI-%s-%s', now()->format('Ymd'), $suffix),
            ]);

            Log::info('UPI payment request created', [
                'request_id' => $request->id,
                'public_ref' => $request->public_ref,
                'created_by' => $actor->id,
            ]);

            return $request->fresh() ?? $request;
        });
    }

    public function renderQrPng(UpiPaymentRequest $request): string
    {
        return $this->qrCards->render(
            $request->upi_uri,
            (string) $request->amount,
            $request->vpa_snapshot,
            $request->public_ref,
        );
    }

    public function sendViaWhatsApp(UpiPaymentRequest $request, User $actor): UpiPaymentRequest
    {
        $request = $this->refreshExpiry($request);
        if ($request->status !== UpiPaymentRequestStatus::Pending) {
            throw ValidationException::withMessages([
                'request' => 'Only pending UPI payment requests can be sent on WhatsApp.',
            ]);
        }

        $png = $this->renderQrPng($request);

        try {
            $delivered = $this->whatsappDelivery->deliver(
                $request->customer_phone,
                $png,
                (string) $request->amount,
                $request->vpa_snapshot,
                $request->public_ref,
                $request->customer_name,
                $actor,
            );
        } catch (Throwable $e) {
            Log::warning('UPI QR WhatsApp send failed', [
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'whatsapp' => $this->friendlyWhatsAppError($e),
            ]);
        }

        $message = $delivered['message'];
        $sentVia = $delivered['mode'] === 'utility_template'
            ? 'whatsapp_utility_template'
            : 'whatsapp_direct_media';

        $request->update([
            'sent_via' => $sentVia,
            'whatsapp_message_id' => $message->wamid,
        ]);

        return $request->fresh() ?? $request;
    }

    public function verifyPayment(
        UpiPaymentRequest $request,
        User $actor,
        string $utr,
        float|string $confirmedAmount,
        bool $bankChecked,
        bool $creditRadiumMoneyWallet = true,
    ): UpiPaymentRequest {
        if (! $actor->can(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY)) {
            abort(403);
        }

        $utr = PosUpiVerificationService::normalizeUtr($utr);
        if ($utr === '') {
            throw ValidationException::withMessages([
                'utr' => 'Enter the UTR / bank reference.',
            ]);
        }

        if (! $bankChecked) {
            throw ValidationException::withMessages([
                'bank_checked' => 'Confirm that you checked the live bank account for this credit.',
            ]);
        }

        $request = $this->refreshExpiry($request);

        try {
            return DB::transaction(function () use ($request, $actor, $utr, $confirmedAmount, $creditRadiumMoneyWallet): UpiPaymentRequest {
                $locked = UpiPaymentRequest::query()->lockForUpdate()->findOrFail($request->id);

                if ($locked->status === UpiPaymentRequestStatus::Verified) {
                    return $locked;
                }

                if ($locked->status !== UpiPaymentRequestStatus::Pending) {
                    throw ValidationException::withMessages([
                        'request' => $locked->status === UpiPaymentRequestStatus::Expired
                            ? 'This UPI payment request expired before it was verified.'
                            : 'This UPI payment request is no longer pending.',
                    ]);
                }

                if ($locked->expires_at !== null && $locked->expires_at->isPast()) {
                    throw ValidationException::withMessages([
                        'request' => 'This UPI payment request expired before it was verified.',
                    ]);
                }

                $duplicate = UpiPaymentRequest::query()
                    ->where('utr', $utr)
                    ->where('id', '!=', $locked->id)
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'utr' => 'That UTR is already recorded on another verified UPI payment.',
                    ]);
                }

                $expected = PosUpiUriBuilder::formatAmount($locked->amount);
                $confirmed = PosUpiUriBuilder::formatAmount($confirmedAmount);
                if ($confirmed !== $expected) {
                    throw ValidationException::withMessages([
                        'confirmed_amount' => 'Confirmed amount must exactly match the requested amount ('.$expected.').',
                    ]);
                }

                $locked->update([
                    'status' => UpiPaymentRequestStatus::Verified,
                    'utr' => $utr,
                    'verified_by' => $actor->id,
                    'verified_at' => now(),
                    'bank_checked_at' => now(),
                ]);

                $locked = $locked->fresh() ?? $locked;

                if ($creditRadiumMoneyWallet) {
                    $this->walletCreditor->creditVerifiedRequest($locked);
                }

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'utr' => 'That UTR is already recorded on another verified UPI payment.',
            ]);
        }
    }

    public function cancel(UpiPaymentRequest $request, User $actor, ?string $reason = null): UpiPaymentRequest
    {
        if ($request->status !== UpiPaymentRequestStatus::Pending) {
            throw ValidationException::withMessages([
                'request' => 'Only pending requests can be cancelled.',
            ]);
        }

        $request->update([
            'status' => UpiPaymentRequestStatus::Cancelled,
            'cancelled_at' => now(),
            'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Cancelled',
        ]);

        return $request->fresh() ?? $request;
    }

    public function refreshExpiry(UpiPaymentRequest $request): UpiPaymentRequest
    {
        if ($request->status !== UpiPaymentRequestStatus::Pending) {
            return $request;
        }

        if ($request->expires_at === null || $request->expires_at->isFuture()) {
            return $request;
        }

        $request->update([
            'status' => UpiPaymentRequestStatus::Expired,
        ]);

        return $request->fresh() ?? $request;
    }

    private function friendlyWhatsAppError(Throwable $e): string
    {
        $message = trim($e->getMessage());
        if ($message === '') {
            return 'WhatsApp could not deliver the QR image. You can still download the PNG or copy the UPI ID.';
        }

        if (str_contains(strtolower($message), '24') || str_contains(strtolower($message), 'window')) {
            return 'WhatsApp 24-hour reply window is closed for this customer. Download the QR PNG or copy the UPI details instead.';
        }

        return 'WhatsApp could not deliver the QR image: '.$message.' You can still download the PNG or copy the UPI ID.';
    }
}
