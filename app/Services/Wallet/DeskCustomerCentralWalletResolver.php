<?php

namespace App\Services\Wallet;

use App\CentralWallet\Application\CashfreeCentralCustomerBinder;
use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Domain\Enums\AccountLinkStatus;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletAccountLink;
use App\CentralWallet\Support\TrustedVerificationMethod;
use App\Models\Incident;
use App\Models\Order;
use App\Services\IncomingEmail\IncomingEmailConversationService;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Resolves one Desk customer and that customer's Central Wallet from a case.
 *
 * Priority 1: authoritative order.customer_id (Cashfree bind + email conflict guard).
 * Priority 2: verified desk_email credential for order.customer_email.
 * Priority 3: only when the case has no customer email (missing order, blank email,
 * or a Desk mailbox such as mail@radiumbox.com). Then a single inbound customer
 * email may resolve when it maps to exactly one verified customer and one wallet.
 * Revoked or untrusted account links block that fallback. This path only reads.
 */
final class DeskCustomerCentralWalletResolver
{
    public function __construct(
        private readonly CustomerIdentitySubjectHasher $hasher,
        private readonly CashfreeCentralCustomerBinder $cashfreeBinder,
    ) {}

    /**
     * @return array{
     *     state: 'resolved',
     *     customer_id: string,
     *     central_wallet_id: string,
     *     wallet_status: string,
     * }|array{state: 'unresolved'}
     */
    public function forIncident(Incident $incident): array
    {
        $incident->loadMissing('order');

        if ($incident->order !== null) {
            $fromOrder = $this->forOrder($incident->order);
            if (($fromOrder['state'] ?? '') === 'resolved') {
                return $fromOrder;
            }
        }

        return $this->resolveFromCaseCustomerEmail($incident);
    }

    /**
     * Same wallet chain Customer 360 uses for a Desk order (customer_id bind, then verified email).
     *
     * @return array{
     *     state: 'resolved',
     *     customer_id: string,
     *     central_wallet_id: string,
     *     wallet_status: string,
     * }|array{state: 'unresolved'}
     */
    public function forOrder(Order $order): array
    {
        $recordedCustomerId = trim((string) ($order->customer_id ?? ''));
        if ($recordedCustomerId !== '' && Str::isUuid($recordedCustomerId)) {
            if ($this->orderRecordConflictsWithEmailIdentity($order, $recordedCustomerId)) {
                return ['state' => 'unresolved'];
            }

            $fromOrder = $this->cashfreeBinder->resolveCustomerWallet($recordedCustomerId);
            if ($fromOrder !== null) {
                return $fromOrder;
            }

            return ['state' => 'unresolved'];
        }

        $orderEmail = $this->normalizedEmail($order->customer_email);
        if ($orderEmail !== null && ! $this->isDeskMailbox($orderEmail)) {
            return $this->resolveFromVerifiedEmail($orderEmail);
        }

        return ['state' => 'unresolved'];
    }

    /**
     * @return array{
     *     state: 'resolved',
     *     customer_id: string,
     *     central_wallet_id: string,
     *     wallet_status: string,
     * }|array{state: 'unresolved'}
     */
    private function orderCustomerConflictsWithEmailIdentity(Incident $incident, string $boundCustomerId): bool
    {
        $incident->loadMissing('order');
        if ($incident->order === null) {
            return false;
        }

        return $this->orderRecordConflictsWithEmailIdentity($incident->order, $boundCustomerId);
    }

    private function orderRecordConflictsWithEmailIdentity(Order $order, string $boundCustomerId): bool
    {
        $email = strtolower(trim((string) ($order->customer_email ?? '')));
        if ($email === '') {
            return false;
        }

        try {
            $hash = $this->hasher->hashVerifiedEmail($email);
        } catch (InvalidArgumentException) {
            return false;
        }

        $customerIds = CentralCustomerIdentityCredential::query()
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

        if ($customerIds->count() === 0) {
            return false;
        }

        if ($customerIds->count() > 1) {
            return true;
        }

        return (string) $customerIds->first() !== $boundCustomerId;
    }

    /**
     * @return array{
     *     state: 'resolved',
     *     customer_id: string,
     *     central_wallet_id: string,
     *     wallet_status: string,
     * }|array{state: 'unresolved'}
     */
    private function resolveFromCaseCustomerEmail(Incident $incident): array
    {
        $emails = $this->inboundCustomerEmails($incident);
        if (count($emails) !== 1) {
            return ['state' => 'unresolved'];
        }

        $resolved = $this->resolveFromVerifiedEmail($emails[0]);
        if (($resolved['state'] ?? '') !== 'resolved') {
            return ['state' => 'unresolved'];
        }

        if (! $this->accountLinkAllowsCaseFallback($resolved['customer_id'], $resolved['central_wallet_id'])) {
            return ['state' => 'unresolved'];
        }

        return $resolved;
    }

    /**
     * @return array{
     *     state: 'resolved',
     *     customer_id: string,
     *     central_wallet_id: string,
     *     wallet_status: string,
     * }|array{state: 'unresolved'}
     */
    private function resolveFromVerifiedEmail(string $email): array
    {
        try {
            $hash = $this->hasher->hashVerifiedEmail($email);
        } catch (InvalidArgumentException) {
            return ['state' => 'unresolved'];
        }

        $customerIds = CentralCustomerIdentityCredential::query()
            ->where('credential_type', CustomerIdentityCredentialType::VerifiedEmail)
            ->where('provider', CashfreeCentralCustomerBinder::PROVIDER_DESK_EMAIL)
            ->where('subject_hash', $hash)
            ->whereNotNull('verified_at')
            ->pluck('desk_customer_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        if ($customerIds->count() !== 1) {
            return ['state' => 'unresolved'];
        }

        $customer = CentralCustomer::query()->find($customerIds->first());
        if ($customer === null || trim((string) $customer->central_wallet_id) === '') {
            return ['state' => 'unresolved'];
        }

        $centralWalletId = (string) $customer->central_wallet_id;
        $ownerIds = CentralCustomer::query()
            ->where('central_wallet_id', $centralWalletId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id);

        if ($ownerIds->count() !== 1 || $ownerIds->first() !== (string) $customer->id) {
            return ['state' => 'unresolved'];
        }

        $wallet = CentralWallet::query()->find($centralWalletId);
        if ($wallet === null) {
            return ['state' => 'unresolved'];
        }

        return [
            'state' => 'resolved',
            'customer_id' => (string) $customer->id,
            'central_wallet_id' => $centralWalletId,
            'wallet_status' => (string) $wallet->status,
        ];
    }

    /**
     * Credential-only identity is enough when the customer has no account link.
     * An existing link must be active and use a trusted verification method.
     */
    private function accountLinkAllowsCaseFallback(string $customerId, string $centralWalletId): bool
    {
        $links = CentralWalletAccountLink::query()
            ->where('desk_customer_id', $customerId)
            ->where('central_wallet_id', $centralWalletId)
            ->get();

        if ($links->isEmpty()) {
            return true;
        }

        return $links->contains(function (CentralWalletAccountLink $link): bool {
            if ($link->revoked_at !== null || $link->status !== AccountLinkStatus::Active) {
                return false;
            }

            return TrustedVerificationMethod::isTrusted($link->verification_method);
        });
    }

    /**
     * @return list<string>
     */
    private function inboundCustomerEmails(Incident $incident): array
    {
        $emails = [];

        foreach (IncomingEmailConversationService::inboundQuery($incident)->get(['from_email', 'mailbox']) as $message) {
            $from = $this->normalizedEmail($message->from_email);
            if ($from === null || $this->isDeskMailbox($from)) {
                continue;
            }

            $mailbox = $this->normalizedEmail($message->mailbox);
            if ($mailbox !== null && $from === $mailbox) {
                continue;
            }

            $emails[$from] = $from;
        }

        return array_values($emails);
    }

    private function normalizedEmail(mixed $email): ?string
    {
        $normalized = strtolower(trim((string) $email));
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $normalized;
    }

    private function isDeskMailbox(string $email): bool
    {
        return in_array($email, $this->deskMailboxAddresses(), true);
    }

    /**
     * @return list<string>
     */
    private function deskMailboxAddresses(): array
    {
        $addresses = ['mail@radiumbox.com'];

        $named = config('inbound_email.mailboxes', []);
        if (is_array($named)) {
            foreach ($named as $mailbox => $channel) {
                $addresses[] = is_string($mailbox) ? $mailbox : (string) $channel;
            }
        }

        foreach (['inbound_email.reply.mailboxes', 'inbound_email.gmail.sync_mailboxes'] as $key) {
            $list = config($key, []);
            if (! is_array($list)) {
                continue;
            }

            foreach ($list as $mailbox) {
                $addresses[] = (string) $mailbox;
            }
        }

        $normalized = [];
        foreach ($addresses as $address) {
            $email = $this->normalizedEmail($address);
            if ($email !== null) {
                $normalized[$email] = $email;
            }
        }

        return array_values($normalized);
    }
}
