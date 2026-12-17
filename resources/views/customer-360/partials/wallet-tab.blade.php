@php
    $state = $ledger['state'] ?? 'unavailable';
    $wallet = is_array($ledger['wallet'] ?? null) ? $ledger['wallet'] : null;
    $transactions = $ledger['transactions'] ?? [];
    $pagination = $ledger['pagination'] ?? [];
    $filters = $filters ?? [];
    $shortIdentifier = function (?string $value): string {
        $value = trim((string) $value);
        if ($value === '' || strlen($value) <= 22) {
            return $value;
        }

        return substr($value, 0, 8).'…'.substr($value, -4);
    };
    $amountPrefix = [
        'credit' => '+',
        'debit' => '−',
        'reversal' => '+',
    ];
    $typeLabels = [
        'credit' => 'Credit',
        'debit' => 'Debit',
        'reversal' => 'Reversal',
    ];
    $ledgerState = (string) ($ledger['ledger_display_state'] ?? '');
    $typeFilter = strtolower(trim((string) ($filters['type'] ?? 'all')));
    $referenceFilter = trim((string) ($filters['business_reference'] ?? ''));
    $walletFilterActive = ($typeFilter !== '' && $typeFilter !== 'all') || $referenceFilter !== '';
    $transactionCount = is_countable($transactions) ? count($transactions) : 0;
    $showWalletFilters = $walletFilterActive
        || $transactionCount > 5
        || !empty($pagination['has_more']);
    $reservedAmount = is_array($wallet) ? (float) ($wallet['reserved'] ?? 0) : 0.0;
@endphp

<div class="c360-wallet customer-360-wallet-ledger" data-wallet-ledger-root data-c360-wallet-layout="compact">
    @if($state === 'unresolved')
        <div class="alert alert-warning mb-0" role="status">
            This case is not linked to a Desk customer for this order, so Radium Money is not shown.
        </div>
    @elseif($state !== 'ready' || $wallet === null)
        <div class="alert alert-danger mb-0" role="alert">
            Radium Money is temporarily unavailable. The balance is not shown.
        </div>
    @else
        <header class="c360-wallet-head">
            <p class="c360-wallet-meta">
                <span class="c360-wallet-kicker">Radium Money</span>
                <span class="c360-wallet-id">ID <span class="c360-wallet-id__value">{{ $wallet['masked_id'] }}</span></span>
            </p>
            @if($reservedAmount > 0)
                <p class="c360-wallet-note">Reserved ₹{{ number_format($reservedAmount, 2) }}</p>
            @endif
        </header>

        @if(!empty($ledger['wallet_authority_gaps']))
            <div class="alert alert-warning mb-3" role="status">
                <p class="mb-2 fw-semibold">Refund reconciliation required</p>
                @foreach($ledger['wallet_authority_gaps'] as $gap)
                    <p class="mb-2">
                        Refund <code>{{ $gap['reference_no'] }}</code> for ₹{{ number_format((float) $gap['refund_amount'], 2) }}
                        was processed through the original website's wallet, but the matching Radium Money credit has not been recorded.
                        The Radium Money balance shown here is ₹{{ number_format((float) ($wallet['available'] ?? 0), 2) }}.
                        Do not issue another credit until the existing wallet records have been reconciled.
                    </p>
                @endforeach
            </div>
        @endif

        <p class="small text-danger mb-0 d-none" data-wallet-ledger-error role="alert"></p>

        @if($showWalletFilters)
        <form method="GET"
              action="{{ $loadMoreUrl }}"
              class="c360-wallet-filters"
              data-wallet-ledger-filter-form>
            <div>
                <label class="c360-wallet-label" for="wallet-ledger-type">Type</label>
                <select id="wallet-ledger-type" name="type" class="form-select form-select-sm">
                    @foreach(['all' => 'All', 'credit' => 'Credits', 'debit' => 'Debits', 'reversal' => 'Reversals'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['type'] ?? 'all') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="c360-wallet-label" for="wallet-ledger-reference">Business reference</label>
                <input id="wallet-ledger-reference"
                       type="text"
                       name="business_reference"
                       class="form-control form-control-sm"
                       value="{{ $filters['business_reference'] ?? '' }}"
                       maxlength="191">
            </div>
            <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
        </form>
        @endif

        @if(!empty($ledger['empty_message']))
            <div class="alert alert-light border mb-0">{{ $ledger['empty_message'] }}</div>
        @endif

        <ul class="c360-wallet-list" data-wallet-ledger-list>
            @foreach($transactions as $row)
                @php
                    $entryType = (string) ($row['entry_type'] ?? '');
                    $businessReference = (string) ($row['business_reference'] ?? '');
                    $sourceReference = (string) ($row['source_reference'] ?? '');
                    $reservationId = (string) ($row['reservation_id'] ?? '');
                    $correlationId = (string) ($row['correlation_id'] ?? '');
                    $status = strtolower(trim((string) ($row['status'] ?? '')));
                    $currency = strtoupper(trim((string) ($row['currency'] ?? '')));
                    $originalLedgerEntryId = $row['original_ledger_entry_id'] ?? null;
                    $businessRefTruncated = $businessReference !== '' && strlen($businessReference) > 22;
                    $typeLabel = $typeLabels[$entryType] ?? ucfirst($entryType);
                @endphp
                <li class="c360-wallet-entry" data-wallet-ledger-entry data-entry-type="{{ $entryType }}">
                    <div class="c360-wallet-line">
                        <span class="c360-wallet-line__start">
                            <span class="c360-wallet-amount c360-wallet-amount--{{ $entryType }}">{{ $amountPrefix[$entryType] ?? '' }}₹{{ number_format((float) $row['amount'], 2) }}</span>
                            @if($typeLabel !== '')
                                <span class="c360-wallet-type">{{ $typeLabel }}</span>
                            @endif
                        </span>
                        <time class="c360-wallet-when" datetime="{{ $row['posted_at'] }}">{{ $row['posted_at'] ?? '—' }}</time>
                    </div>
                    <div class="c360-wallet-sub">
                        <span class="c360-wallet-ref" title="{{ $businessReference }}">
                            @if($businessReference !== '')
                                @if(!empty($row['desk_order_id']))
                                    <a href="{{ route('orders.show', $row['desk_order_id']) }}">{{ $businessReference }}</a>
                                @elseif(!empty($row['can_view_refund']) && !empty($row['desk_refund_id']))
                                    <a href="{{ route('refunds.show', $row['desk_refund_id']) }}">{{ $businessReference }}</a>
                                @else
                                    {{ $businessReference }}
                                @endif
                            @else
                                —
                            @endif
                        </span>
                        <span class="c360-wallet-sub__end">
                            <span class="c360-wallet-site" title="{{ $row['source_system'] }}">{{ $row['source_label'] }}</span>
                            <span class="c360-wallet-ledger-id">#{{ $row['ledger_entry_id'] }}</span>
                        </span>
                    </div>
                    <details class="c360-wallet-more">
                        <summary>Details</summary>
                        <dl class="c360-wallet-facts">
                            <dt>Website</dt>
                            <dd>{{ $row['source_system'] }}</dd>
                            @if($status !== '' && $status !== 'posted')
                                <dt>Status</dt>
                                <dd>{{ $row['status'] }}</dd>
                            @endif
                            @if($sourceReference !== '')
                                <dt>Source ref</dt>
                                <dd>
                                    <x-customer-360-inline-copy :value="$sourceReference" label="Source reference" copy-key="source-reference">
                                        {{ $shortIdentifier($sourceReference) }}
                                    </x-customer-360-inline-copy>
                                </dd>
                            @endif
                            @if($correlationId !== '')
                                <dt>Correlation</dt>
                                <dd>
                                    <x-customer-360-inline-copy :value="$correlationId" label="Correlation ID" copy-key="correlation-id">
                                        {{ $shortIdentifier($correlationId) }}
                                    </x-customer-360-inline-copy>
                                </dd>
                            @endif
                            @if($reservationId !== '')
                                <dt>Reservation</dt>
                                <dd>
                                    <x-customer-360-inline-copy :value="$reservationId" label="Reservation ID" copy-key="reservation-id">
                                        {{ $shortIdentifier($reservationId) }}
                                    </x-customer-360-inline-copy>
                                </dd>
                            @endif
                            @if($originalLedgerEntryId)
                                <dt>Reversal</dt>
                                <dd>Reverses #{{ $originalLedgerEntryId }}</dd>
                            @endif
                            @if($businessRefTruncated)
                                <dt>Business ref</dt>
                                <dd>{{ $businessReference }}</dd>
                            @endif
                            @if($currency !== '' && $currency !== 'INR')
                                <dt>Currency</dt>
                                <dd>{{ $row['currency'] }}</dd>
                            @endif
                        </dl>
                    </details>
                </li>
            @endforeach
        </ul>

        @if($transactions === [] && ($ledger['ledger_display_state'] ?? '') === 'no_filter_matches')
            <p class="c360-wallet-empty">No transactions match the current filters.</p>
        @endif

        @if(!empty($pagination['has_more']) && !empty($pagination['next_cursor']))
            <div class="c360-wallet-more-page">
                <button type="button"
                        class="btn btn-outline-secondary btn-sm"
                        data-wallet-ledger-load-more
                        data-next-cursor="{{ $pagination['next_cursor'] }}"
                        data-load-url="{{ $loadMoreUrl }}">
                    Load more
                </button>
            </div>
        @endif
    @endif
</div>