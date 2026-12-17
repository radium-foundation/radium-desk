<?php

namespace App\Services\Finance;

use App\CentralWallet\Application\CashfreeCentralCustomerBinder;
use App\CentralWallet\Application\CentralWalletDeskCustomerEnsurer;
use App\CentralWallet\Application\CentralWalletService;
use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Application\IntegrationSourceSystemResolver;
use App\CentralWallet\Application\LedgerService;
use App\CentralWallet\Domain\Cwid;
use App\CentralWallet\Domain\Enums\AccountLinkStatus;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletAccountLink;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Models\CentralWalletManualCreditRequest;
use App\Models\User;
use App\Services\AuditLogService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class RadiumMoneyManualCreditService
{
    public const WALLET_MISSING_MESSAGE = 'No Radium Money wallet yet — approving a credit will create one automatically';

    /**
     * Customer-visible ledger source for wallet history ({@see LedgerEntryReadService::listCustomerHistoryForWallet}).
     * Internal Central Wallet calls must name a source system; finance metadata records the true origin.
     */
    private const LEDGER_SOURCE_SYSTEM = 'radiumbox.com';

    private const LEDGER_CALLER_ID = 'central_wallet_service';

    private const MIN_AMOUNT = '1.00';

    private const MAX_AMOUNT = '100000.00';

    public function __construct(
        private readonly CustomerIdentitySubjectHasher $hasher,
        private readonly CentralWalletService $wallets,
        private readonly CentralWalletDeskCustomerEnsurer $deskCustomers,
        private readonly LedgerService $ledger,
        private readonly IntegrationSourceSystemResolver $sourceSystems,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array{
     *     query: string,
     *     state: string,
     *     message: ?string,
     *     email: ?string,
     *     phone: ?string,
     *     customer_id: ?string,
     *     central_wallet_id: ?string,
     *     available_balance: ?string,
     *     reserved_balance: ?string,
     *     radiumbox_linked: bool,
     *     account_links: list<array{site: string, status: string, verification_method: ?string, label: string}>,
     *     link_badge: string,
     *     candidates: list<array{central_wallet_id: string, email: ?string, phone: ?string, available_balance: string, link_badge: string}>,
     *     entries: list<array{id: int, entry_type: string, amount: string, business_reference: ?string, source_system: string, posted_at: ?string}>
     * }
     */
    public function lookup(string $query): array
    {
        $query = trim($query);
        $empty = $this->emptyLookup($query, 'not_found', 'No matching Radium Money customer.');

        if ($query === '') {
            return $empty;
        }

        $cwid = $this->cwidOrNull($query);
        if ($cwid !== null) {
            $customer = CentralCustomer::query()->where('central_wallet_id', $cwid)->first();
            if ($customer === null) {
                return $empty;
            }

            return $this->presentCustomer($query, $customer, null, null);
        }

        $email = $this->normalizedEmailOrNull($query);
        if ($email !== null) {
            $customers = $this->customersForEmail($email);
            if ($customers->count() > 1) {
                return $this->presentAmbiguous(
                    $query,
                    $customers,
                    'More than one Radium Money customer matches this email.',
                    $email,
                    null,
                );
            }

            if ($customers->count() === 1) {
                return $this->presentCustomer($query, $customers->first(), $email, null);
            }

            return $this->emptyLookup($query, 'wallet_missing', self::WALLET_MISSING_MESSAGE, $email);
        }

        $phone = $this->phoneE164OrNull($query);
        if ($phone !== null) {
            $customers = $this->customersForPhone($phone);
            if ($customers->count() > 1) {
                return $this->presentAmbiguous(
                    $query,
                    $customers,
                    'More than one Radium Money customer matches this phone.',
                    null,
                    $phone,
                );
            }

            if ($customers->count() === 1) {
                return $this->presentCustomer($query, $customers->first(), null, $phone);
            }
        }

        return $empty;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function submit(User $actor, array $input): CentralWalletManualCreditRequest
    {
        $email = $this->requireEmail($input['customer_email'] ?? null);
        $amount = $this->requireAmount($input['amount'] ?? null);
        $category = $this->requireReasonCategory($input['reason_category'] ?? null);
        $note = $this->requireNote($input['reason_note'] ?? null, 'reason_note', 'A reason note is required.');
        $phone = $this->optionalPhone($input['customer_phone'] ?? null);
        $reference = $this->optionalReference($input['business_reference'] ?? null);

        $request = CentralWalletManualCreditRequest::query()->create([
            'credit_type' => CentralWalletManualCreditRequest::CREDIT_TYPE_CASH_BALANCE,
            'customer_email' => $email,
            'customer_phone' => $phone,
            'amount' => $amount,
            'reason_category' => $category,
            'reason_note' => $note,
            'business_reference' => $reference,
            'status' => CentralWalletManualCreditRequest::STATUS_PENDING,
            'requested_by' => $actor->id,
            'idempotency_key' => 'finance-manual-credit-'.Str::uuid(),
        ]);

        $this->audit->log(
            userId: $actor->id,
            event: 'finance.manual_credit.requested',
            auditable: $request,
            newValues: [
                'credit_type' => $request->credit_type,
                'customer_email' => $request->customer_email,
                'amount' => (string) $request->amount,
                'reason_category' => $request->reason_category,
                'business_reference' => $request->business_reference,
                'status' => $request->status,
                'idempotency_key' => $request->idempotency_key,
            ],
        );

        return $request;
    }

    public function approve(CentralWalletManualCreditRequest $request, User $reviewer): CentralWalletManualCreditRequest
    {
        $this->assertChecker($reviewer);

        return DB::transaction(function () use ($request, $reviewer): CentralWalletManualCreditRequest {
            $locked = $this->lockPending($request, 'Only a pending request can be approved.');
            $email = $this->requireEmail($locked->customer_email);
            $amount = $this->requireAmount($locked->amount);
            $category = $this->requireReasonCategory($locked->reason_category);
            $note = $this->requireNote($locked->reason_note, 'reason_note', 'A reason note is required.');

            $correlationId = $this->correlationIdFor((string) $locked->idempotency_key);
            [$customer, $wallet] = $this->ensureCustomerWallet($email, $correlationId);

            $businessReference = trim((string) ($locked->business_reference ?? ''));
            if ($businessReference === '') {
                $businessReference = 'MANUAL-CREDIT-'.$locked->id;
            }

            $entry = $this->postIdempotentCredit(
                wallet: $wallet,
                amount: $amount,
                idempotencyKey: (string) $locked->idempotency_key,
                businessReference: $businessReference,
                correlationId: $correlationId,
                metadata: [
                    'origin' => 'finance_manual_credit',
                    'credit_type' => $locked->credit_type,
                    'requested_by' => (int) $locked->requested_by,
                    'approved_by' => (int) $reviewer->id,
                    'reason_category' => $category,
                    'reason_note' => $note,
                    'idempotency_key' => (string) $locked->idempotency_key,
                ],
            );

            $locked->forceFill([
                'status' => CentralWalletManualCreditRequest::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'central_customer_id' => $customer->id,
                'central_wallet_id' => $wallet->id,
                'ledger_entry_id' => $entry->id,
            ])->save();

            $this->audit->log(
                userId: $reviewer->id,
                event: 'finance.manual_credit.approved',
                auditable: $locked,
                oldValues: ['status' => CentralWalletManualCreditRequest::STATUS_PENDING],
                newValues: [
                    'status' => CentralWalletManualCreditRequest::STATUS_APPROVED,
                    'central_customer_id' => $customer->id,
                    'central_wallet_id' => $wallet->id,
                    'ledger_entry_id' => $entry->id,
                    'amount' => $amount,
                    'source_system' => self::LEDGER_SOURCE_SYSTEM,
                ],
            );

            return $locked->fresh() ?? $locked;
        });
    }

    public function reject(CentralWalletManualCreditRequest $request, User $reviewer, mixed $reason): CentralWalletManualCreditRequest
    {
        $this->assertChecker($reviewer);
        $rejectionReason = $this->requireNote($reason, 'rejection_reason', 'A rejection reason is required.');

        return DB::transaction(function () use ($request, $reviewer, $rejectionReason): CentralWalletManualCreditRequest {
            $locked = $this->lockPending($request, 'Only a pending request can be rejected.');

            $locked->forceFill([
                'status' => CentralWalletManualCreditRequest::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'rejection_reason' => $rejectionReason,
            ])->save();

            $this->audit->log(
                userId: $reviewer->id,
                event: 'finance.manual_credit.rejected',
                auditable: $locked,
                oldValues: ['status' => CentralWalletManualCreditRequest::STATUS_PENDING],
                newValues: [
                    'status' => CentralWalletManualCreditRequest::STATUS_REJECTED,
                    'rejection_reason' => $rejectionReason,
                ],
            );

            return $locked->fresh() ?? $locked;
        });
    }

    private function assertChecker(User $reviewer): void
    {
        if (! $reviewer->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            throw new AuthorizationException('Only a superadmin can review manual Radium Money credits.');
        }
    }

    private function lockPending(CentralWalletManualCreditRequest $request, string $message): CentralWalletManualCreditRequest
    {
        $locked = CentralWalletManualCreditRequest::query()
            ->whereKey($request->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->status !== CentralWalletManualCreditRequest::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => $message,
            ]);
        }

        return $locked;
    }

    /**
     * @return array{0: CentralCustomer, 1: CentralWallet}
     */
    private function ensureCustomerWallet(string $email, string $correlationId): array
    {
        $customers = $this->customersForEmail($email);
        if ($customers->count() > 1) {
            throw ValidationException::withMessages([
                'customer_email' => 'More than one Radium Money customer matches this email.',
            ]);
        }

        if ($customers->count() === 1) {
            $customer = $customers->first();
            $wallet = CentralWallet::query()->find($customer->central_wallet_id);
            if ($wallet === null) {
                throw ValidationException::withMessages([
                    'customer_email' => 'This customer has no Central Wallet to credit.',
                ]);
            }

            $this->ensureDeskEmailCredential($customer, $this->hasher->hashVerifiedEmail($email));

            return [$customer, $wallet];
        }

        $hash = $this->hasher->hashVerifiedEmail($email);
        $wallet = $this->wallets->create($correlationId);
        $customer = $this->deskCustomers->ensureForWallet($wallet->id);
        $this->createDeskEmailCredential($customer, $hash);

        return [$customer, $wallet];
    }

    private function ensureDeskEmailCredential(CentralCustomer $customer, string $hash): void
    {
        $exists = CentralCustomerIdentityCredential::query()
            ->where('desk_customer_id', $customer->id)
            ->where('credential_type', CustomerIdentityCredentialType::VerifiedEmail)
            ->where('provider', CashfreeCentralCustomerBinder::PROVIDER_DESK_EMAIL)
            ->where('subject_hash', $hash)
            ->whereNotNull('verified_at')
            ->exists();

        if ($exists) {
            return;
        }

        $this->createDeskEmailCredential($customer, $hash);
    }

    private function createDeskEmailCredential(CentralCustomer $customer, string $hash): void
    {
        try {
            CentralCustomerIdentityCredential::query()->create([
                'desk_customer_id' => $customer->id,
                'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
                'provider' => CashfreeCentralCustomerBinder::PROVIDER_DESK_EMAIL,
                'subject_hash' => $hash,
                'verified_at' => now(),
                'metadata' => [
                    'source' => 'finance_manual_credit',
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'customer_email' => 'This email is already verified on another Radium Money customer.',
            ]);
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'central_customer_credentials_subject_uq')) {
                throw ValidationException::withMessages([
                    'customer_email' => 'This email is already verified on another Radium Money customer.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function postIdempotentCredit(
        CentralWallet $wallet,
        string $amount,
        string $idempotencyKey,
        string $businessReference,
        string $correlationId,
        array $metadata,
    ): CentralWalletLedgerEntry {
        $existing = CentralWalletLedgerEntry::query()
            ->where('source_reference', $idempotencyKey)
            ->where('entry_type', LedgerEntryType::Credit)
            ->first();

        if ($existing !== null) {
            if ($existing->central_wallet_id !== $wallet->id || bccomp((string) $existing->amount, $amount, 2) !== 0) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'This manual credit was already posted with different details.',
                ]);
            }

            return $existing;
        }

        try {
            $sourceSystem = $this->sourceSystems->resolveAuthoritative(
                self::LEDGER_CALLER_ID,
                self::LEDGER_SOURCE_SYSTEM,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'source_system' => $exception->getMessage(),
            ]);
        }

        try {
            return $this->ledger->appendEntry(
                centralWalletId: $wallet->id,
                entryType: LedgerEntryType::Credit,
                amount: $amount,
                sourceSystem: $sourceSystem,
                correlationId: $correlationId,
                sourceReference: $idempotencyKey,
                businessReference: $businessReference,
                metadata: $metadata,
            );
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'business_reference' => 'A ledger credit with this business reference already exists.',
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'amount' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return Collection<int, CentralCustomer>
     */
    private function customersForEmail(string $email): Collection
    {
        $hash = $this->hasher->hashVerifiedEmail($email);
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

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return CentralCustomer::query()->whereIn('id', $ids->all())->get();
    }

    /**
     * @return Collection<int, CentralCustomer>
     */
    private function customersForPhone(string $e164): Collection
    {
        try {
            $hash = $this->hasher->hashVerifiedMobileE164($e164);
        } catch (InvalidArgumentException) {
            return new Collection;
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

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return CentralCustomer::query()->whereIn('id', $ids->all())->get();
    }

    /**
     * @return array{
     *     query: string,
     *     state: string,
     *     message: ?string,
     *     email: ?string,
     *     phone: ?string,
     *     customer_id: ?string,
     *     central_wallet_id: ?string,
     *     available_balance: ?string,
     *     reserved_balance: ?string,
     *     radiumbox_linked: bool,
     *     account_links: list<array{site: string, status: string, verification_method: ?string, label: string}>,
     *     entries: list<array{id: int, entry_type: string, amount: string, business_reference: ?string, source_system: string, posted_at: ?string}>
     * }
     */
    private function presentCustomer(string $query, CentralCustomer $customer, ?string $email, ?string $phone): array
    {
        $walletId = (string) $customer->central_wallet_id;
        $links = CentralWalletAccountLink::query()
            ->where('central_wallet_id', $walletId)
            ->orderBy('site_code')
            ->get();

        $entries = CentralWalletLedgerEntry::query()
            ->where('central_wallet_id', $walletId)
            ->orderByDesc('posted_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $radiumboxLinked = $links->contains(function (CentralWalletAccountLink $link): bool {
            return $link->site_code === 'radiumbox.com' && $link->status === AccountLinkStatus::Active;
        });

        $accountLinks = $links->map(function (CentralWalletAccountLink $link): array {
                $status = $link->status instanceof AccountLinkStatus
                    ? str_replace('_', ' ', $link->status->value)
                    : (string) $link->status;
                $statusLabel = ucfirst($status);
                $method = trim((string) ($link->verification_method ?? ''));
                $label = $link->site_code.' · '.$statusLabel;
                if ($method !== '') {
                    $label .= ' · '.$method;
                }

                return [
                    'site' => (string) $link->site_code,
                    'status' => $statusLabel,
                    'verification_method' => $method !== '' ? $method : null,
                    'label' => $label,
                ];
            })->values()->all();

        return [
            'query' => $query,
            'state' => 'found',
            'message' => null,
            'email' => $email,
            'phone' => $phone,
            'customer_id' => (string) $customer->id,
            'central_wallet_id' => $walletId,
            'available_balance' => $this->ledger->availableBalance($walletId),
            'reserved_balance' => $this->ledger->reservedBalance($walletId),
            'radiumbox_linked' => $radiumboxLinked,
            'account_links' => $accountLinks,
            'link_badge' => $this->linkBadge($accountLinks),
            'candidates' => [],
            'entries' => $entries->map(function (CentralWalletLedgerEntry $entry): array {
                $type = $entry->entry_type instanceof LedgerEntryType
                    ? $entry->entry_type->value
                    : (string) $entry->entry_type;

                return [
                    'id' => (int) $entry->id,
                    'entry_type' => $type,
                    'amount' => bcadd((string) $entry->amount, '0', 2),
                    'business_reference' => $entry->business_reference !== null && trim((string) $entry->business_reference) !== ''
                        ? (string) $entry->business_reference
                        : null,
                    'source_system' => (string) $entry->source_system,
                    'posted_at' => $entry->posted_at?->timezone('Asia/Kolkata')->format('d M Y, H:i'),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return array{
     *     query: string,
     *     state: string,
     *     message: ?string,
     *     email: ?string,
     *     phone: ?string,
     *     customer_id: ?string,
     *     central_wallet_id: ?string,
     *     available_balance: ?string,
     *     reserved_balance: ?string,
     *     radiumbox_linked: bool,
     *     account_links: list<array{site: string, status: string, verification_method: ?string, label: string}>,
     *     link_badge: string,
     *     candidates: list<array{central_wallet_id: string, email: ?string, phone: ?string, available_balance: string, link_badge: string}>,
     *     entries: list<array{id: int, entry_type: string, amount: string, business_reference: ?string, source_system: string, posted_at: ?string}>
     * }
     */
    private function emptyLookup(string $query, string $state, ?string $message, ?string $email = null, ?string $phone = null): array
    {
        return [
            'query' => $query,
            'state' => $state,
            'message' => $message,
            'email' => $email,
            'phone' => $phone,
            'customer_id' => null,
            'central_wallet_id' => null,
            'available_balance' => null,
            'reserved_balance' => null,
            'radiumbox_linked' => false,
            'account_links' => [],
            'link_badge' => '',
            'candidates' => [],
            'entries' => [],
        ];
    }

    /**
     * @param  Collection<int, CentralCustomer>  $customers
     * @return array{
     *     query: string,
     *     state: string,
     *     message: ?string,
     *     email: ?string,
     *     phone: ?string,
     *     customer_id: ?string,
     *     central_wallet_id: ?string,
     *     available_balance: ?string,
     *     reserved_balance: ?string,
     *     radiumbox_linked: bool,
     *     account_links: list<array{site: string, status: string, verification_method: ?string, label: string}>,
     *     link_badge: string,
     *     candidates: list<array{central_wallet_id: string, email: ?string, phone: ?string, available_balance: string, link_badge: string}>,
     *     entries: list<array{id: int, entry_type: string, amount: string, business_reference: ?string, source_system: string, posted_at: ?string}>
     * }
     */
    private function presentAmbiguous(
        string $query,
        Collection $customers,
        string $message,
        ?string $email,
        ?string $phone,
    ): array {
        return array_merge($this->emptyLookup($query, 'ambiguous', $message, $email, $phone), [
            'candidates' => $customers
                ->map(fn (CentralCustomer $customer): array => $this->summarizeCandidate($customer, $email, $phone))
                ->values()
                ->all(),
        ]);
    }

    /**
     * @return array{central_wallet_id: string, email: ?string, phone: ?string, available_balance: string, link_badge: string}
     */
    private function summarizeCandidate(CentralCustomer $customer, ?string $email, ?string $phone): array
    {
        $walletId = (string) $customer->central_wallet_id;
        $links = CentralWalletAccountLink::query()
            ->where('central_wallet_id', $walletId)
            ->orderBy('site_code')
            ->get();

        $accountLinks = $links->map(function (CentralWalletAccountLink $link): array {
            $status = $link->status instanceof AccountLinkStatus
                ? str_replace('_', ' ', $link->status->value)
                : (string) $link->status;
            $statusLabel = ucfirst($status);
            $method = trim((string) ($link->verification_method ?? ''));

            return [
                'site' => (string) $link->site_code,
                'status' => $statusLabel,
                'verification_method' => $method !== '' ? $method : null,
                'label' => $link->site_code.' · '.$statusLabel.($method !== '' ? ' · '.$method : ''),
            ];
        })->values()->all();

        return [
            'central_wallet_id' => $walletId,
            'email' => $email,
            'phone' => $phone,
            'available_balance' => $this->ledger->availableBalance($walletId),
            'link_badge' => $this->linkBadge($accountLinks),
        ];
    }

    /**
     * @param  list<array{site: string, status: string, verification_method: ?string, label: string}>  $accountLinks
     */
    private function linkBadge(array $accountLinks): string
    {
        $activeSites = collect($accountLinks)
            ->filter(static fn (array $link): bool => strcasecmp($link['status'], 'Active') === 0)
            ->pluck('site')
            ->unique()
            ->values();

        if ($activeSites->isEmpty()) {
            return 'No linked sites';
        }

        if ($activeSites->count() <= 3) {
            return 'Linked · '.$activeSites->implode(', ');
        }

        return 'Linked · '.$activeSites->count().' sites';
    }

    private function cwidOrNull(string $value): ?string
    {
        try {
            return Cwid::fromString($value)->value;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function normalizedEmailOrNull(mixed $email): ?string
    {
        $normalized = strtolower(trim((string) $email));
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false || strlen($normalized) > 191) {
            return null;
        }

        return $normalized;
    }

    private function requireEmail(mixed $email): string
    {
        $normalized = $this->normalizedEmailOrNull($email);
        if ($normalized === null) {
            throw ValidationException::withMessages([
                'customer_email' => 'Enter a valid customer email.',
            ]);
        }

        return $normalized;
    }

    private function requireAmount(mixed $amount): string
    {
        $raw = trim((string) $amount);
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be a positive number with up to 2 decimal places.',
            ]);
        }

        $normalized = bcadd($raw, '0', 2);
        if (bccomp($normalized, self::MIN_AMOUNT, 2) < 0 || bccomp($normalized, self::MAX_AMOUNT, 2) > 0) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be between ₹1.00 and ₹100,000.00.',
            ]);
        }

        return $normalized;
    }

    private function requireReasonCategory(mixed $category): string
    {
        $value = trim((string) $category);
        if (! array_key_exists($value, CentralWalletManualCreditRequest::REASONS)) {
            throw ValidationException::withMessages([
                'reason_category' => 'Choose a reason category.',
            ]);
        }

        return $value;
    }

    private function requireNote(mixed $note, string $field, string $message): string
    {
        $value = trim((string) $note);
        if ($value === '' || mb_strlen($value) > 5000) {
            throw ValidationException::withMessages([
                $field => $message,
            ]);
        }

        return $value;
    }

    private function optionalPhone(mixed $phone): ?string
    {
        $value = trim((string) $phone);
        if ($value === '') {
            return null;
        }

        if (strlen($value) > 32) {
            throw ValidationException::withMessages([
                'customer_phone' => 'Phone must be 32 characters or fewer.',
            ]);
        }

        return $value;
    }

    private function optionalReference(mixed $reference): ?string
    {
        $value = trim((string) $reference);
        if ($value === '') {
            return null;
        }

        if (strlen($value) > 191) {
            throw ValidationException::withMessages([
                'business_reference' => 'Business reference must be 191 characters or fewer.',
            ]);
        }

        return $value;
    }

    private function phoneE164OrNull(string $query): ?string
    {
        $digits = preg_replace('/\D+/', '', $query) ?? '';
        if (str_starts_with($digits, '91') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) !== 10) {
            return null;
        }

        return '+91'.$digits;
    }

    private function correlationIdFor(string $idempotencyKey): string
    {
        if (preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', $idempotencyKey, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return (string) Str::uuid();
    }
}
