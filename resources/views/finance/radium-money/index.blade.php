@extends('layouts.app')

@section('title', 'Radium Money')

@push('styles')
    <style>
        .radium-money-table th.col-amount,
        .radium-money-table td.col-amount {
            padding-right: 1.25rem;
        }
        .radium-money-table th.col-after-amount,
        .radium-money-table td.col-after-amount {
            padding-left: 0.75rem;
        }
        .radium-money-selected-card {
            border: 1px solid var(--bs-border-color);
            border-radius: 0.5rem;
            background: var(--bs-body-bg);
        }
        .radium-money-link-pill {
            font-size: 0.75rem;
            font-weight: 500;
        }
        .radium-money-page-alert {
            margin-top: -0.25rem;
        }
        body.radium-money-page .toast-container {
            top: 4.5rem;
            bottom: auto !important;
        }
        .radium-money-ledger-amount--credit { color: #16a34a; font-weight: 600; }
        .radium-money-ledger-amount--debit { color: #b91c1c; font-weight: 600; }
        .radium-money-ledger-amount--reversal { color: #b45309; font-weight: 600; }
        .radium-money-ledger-amount--other { color: var(--bs-secondary-color); }
        .radium-money-reject-panel[hidden] { display: none !important; }
    </style>
@endpush

@section('content')
    @php
        $money = fn (?string $amount): string => '₹'.number_format((float) ($amount ?? '0'), 2, '.', ',');
        $lookupState = $lookup['state'] ?? null;
        $customerSelected = $lookup !== null && $lookupState === 'found';
        $walletMissing = $lookup !== null && $lookupState === 'wallet_missing';
        $ambiguous = $lookup !== null && $lookupState === 'ambiguous';
        $prefillEmail = old('customer_email', $lookup['email'] ?? ($walletMissing ? ($lookup['email'] ?? '') : ''));
        $prefillPhone = old('customer_phone', $lookup['phone'] ?? '');
        $hasValidationErrors = $errors->any();
        $showMissingWalletCredit = $walletMissing && ($hasValidationErrors || old('_wallet_missing_credit'));
        $ledgerAmountPresentation = static function (string $entryType, string $amount) use ($money): array {
            $normalized = strtolower($entryType);
            $formatted = $money($amount);

            return match ($normalized) {
                'credit' => ['class' => 'radium-money-ledger-amount--credit', 'text' => '+'.$formatted],
                'debit' => ['class' => 'radium-money-ledger-amount--debit', 'text' => '−'.$formatted],
                'reversal' => ['class' => 'radium-money-ledger-amount--reversal', 'text' => $formatted],
                default => ['class' => 'radium-money-ledger-amount--other', 'text' => $formatted],
            };
        };
    @endphp

    <div class="d-flex align-items-center gap-2 mb-3">
        <x-icons.radium-money width="20" height="20" />
        <h1 class="h4 mb-0">Radium Money</h1>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'radium_money'])

    @if(session('status'))
        <div class="alert alert-success alert-dismissible fade show py-2 small radium-money-page-alert" role="status">
            {{ session('status') }}
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body pb-2">
            <form method="GET" action="{{ route('finance.radium-money.index') }}" class="d-flex flex-wrap gap-2 align-items-end">
                <div class="flex-grow-1" style="min-width: 16rem;">
                    <label class="form-label small text-muted mb-1" for="radium-money-customer">Customer email, phone, or wallet ID</label>
                    <input id="radium-money-customer" type="search" name="customer" class="form-control" value="{{ $query }}" placeholder="name@example.com" autocomplete="off">
                </div>
                <div>
                    <button class="btn btn-outline-secondary">Search</button>
                </div>
            </form>
        </div>
    </div>

    @if($pending->isNotEmpty())
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-2">
                <span class="fw-semibold">Pending approvals</span>
                <span class="badge text-bg-warning ms-1">{{ $pending->count() }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 radium-money-table">
                    <thead>
                        <tr>
                            <th>Email</th>
                            <th class="text-end col-amount">Amount (₹)</th>
                            <th class="col-after-amount">Reason &amp; ref</th>
                            <th>Requested by</th>
                            @if($canReview)
                                <th style="min-width: 14rem;">Review</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pending as $row)
                            @php
                                $preview = $pendingBalancePreviews[$row->id] ?? ['current_balance' => '0.00', 'wallet_exists' => false];
                                $currentBalance = (string) $preview['current_balance'];
                                $newBalance = bcadd($currentBalance, (string) $row->amount, 2);
                            @endphp
                            <tr>
                                <td>
                                    <div>{{ $row->customer_email }}</div>
                                    @if($row->customer_phone)
                                        <div class="text-muted small">{{ $row->customer_phone }}</div>
                                    @endif
                                </td>
                                <td class="text-end fw-semibold col-amount">{{ $money((string) $row->amount) }}</td>
                                <td class="col-after-amount">
                                    <div>{{ $row->reasonLabel() }}</div>
                                    <div class="text-muted small">{{ $row->reason_note }}</div>
                                    @if($row->business_reference)
                                        <div class="small">{{ $row->business_reference }}</div>
                                    @endif
                                </td>
                                <td>{{ $row->requestedBy?->name }}</td>
                                @if($canReview)
                                    <td>
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-success"
                                                data-radium-approve-open
                                                data-request-id="{{ $row->id }}"
                                                data-approve-url="{{ route('finance.radium-money.requests.approve', $row) }}"
                                                data-customer-email="{{ $row->customer_email }}"
                                                data-amount="{{ $money((string) $row->amount) }}"
                                                data-reason="{{ $row->reasonLabel() }}"
                                                data-note="{{ $row->reason_note }}"
                                                data-current-balance="{{ $money($currentBalance) }}"
                                                data-new-balance="{{ $money($newBalance) }}"
                                            >Approve &amp; Credit</button>
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-radium-reject-toggle data-target="radium-reject-{{ $row->id }}">Reject</button>
                                        </div>
                                        <div id="radium-reject-{{ $row->id }}" class="radium-money-reject-panel mt-2" hidden>
                                            <form method="POST" action="{{ route('finance.radium-money.requests.reject', $row) }}" class="d-flex flex-wrap gap-2 align-items-start">
                                                @csrf
                                                @if($query !== '')
                                                    <input type="hidden" name="customer" value="{{ $query }}">
                                                @endif
                                                <input type="text" name="rejection_reason" class="form-control form-control-sm flex-grow-1" placeholder="Rejection reason" required maxlength="5000" style="min-width: 12rem;">
                                                <button type="submit" class="btn btn-sm btn-danger">Confirm reject</button>
                                                <button type="button" class="btn btn-sm btn-link text-muted" data-radium-reject-cancel data-target="radium-reject-{{ $row->id }}">Cancel</button>
                                            </form>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if($ambiguous)
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-2 fw-semibold">Select a customer</div>
            <div class="card-body p-0">
                <p class="text-muted small px-3 pt-3 mb-2">{{ $lookup['message'] }}</p>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Wallet ID</th>
                                <th class="text-end">Available</th>
                                <th>Links</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($lookup['candidates'] as $candidate)
                                <tr>
                                    <td class="font-monospace small">{{ $candidate['central_wallet_id'] }}</td>
                                    <td class="text-end fw-semibold">{{ $money($candidate['available_balance']) }}</td>
                                    <td><span class="badge rounded-pill text-bg-light border radium-money-link-pill">{{ $candidate['link_badge'] }}</span></td>
                                    <td class="text-end">
                                        <a href="{{ route('finance.radium-money.index', ['customer' => $candidate['central_wallet_id']]) }}" class="btn btn-sm btn-outline-primary">Select</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @elseif($customerSelected)
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <div class="radium-money-selected-card p-3 mb-0">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                        <div>
                            @if($lookup['email'])
                                <div class="fw-semibold">{{ $lookup['email'] }}</div>
                            @elseif($lookup['central_wallet_id'])
                                <div class="font-monospace small text-muted">{{ $lookup['central_wallet_id'] }}</div>
                            @endif
                            @if($lookup['phone'])
                                <div class="text-muted small">{{ $lookup['phone'] }}</div>
                            @endif
                            <div class="fs-5 fw-semibold mt-1">{{ $money($lookup['available_balance']) }} <span class="fs-6 fw-normal text-muted">available</span></div>
                            <span class="badge rounded-pill text-bg-light border radium-money-link-pill mt-1">{{ $lookup['link_badge'] }}</span>
                        </div>
                        <div class="d-flex gap-2 small">
                            <a href="{{ route('finance.radium-money.index') }}" class="link-secondary">Clear</a>
                            <span class="text-muted" aria-hidden="true">·</span>
                            <a href="{{ route('finance.radium-money.index') }}" class="link-secondary">Change</a>
                        </div>
                    </div>
                    @if($lookup['account_links'] !== [])
                        <details class="small text-muted mb-3">
                            <summary class="user-select-none">Details</summary>
                            <ul class="mb-0 mt-2 ps-3">
                                @foreach($lookup['account_links'] as $link)
                                    <li>{{ $link['site'] }} · {{ $link['status'] }}@if($link['verification_method']) · {{ $link['verification_method'] }}@endif</li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                    <div class="border-top pt-3">
                        <div class="fw-semibold small mb-2">Manual credit</div>
                        @include('finance.radium-money.partials.manual-credit-form', [
                            'prefillEmail' => $prefillEmail !== '' ? $prefillEmail : $lookup['email'],
                            'prefillPhone' => $prefillPhone,
                            'lockCustomerEmail' => ($prefillEmail !== '' ? $prefillEmail : $lookup['email']) !== '',
                            'reasonOptions' => $reasonOptions,
                        ])
                    </div>
                </div>
            </div>
        </div>

        @if($lookup['entries'] === [])
            <p class="text-muted small mb-3">No ledger entries yet.</p>
        @else
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-white py-2 fw-semibold">Transaction history</div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 radium-money-table">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Type</th>
                                <th class="text-end col-amount">Amount</th>
                                <th class="col-after-amount">Reference</th>
                                <th>Source</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($lookup['entries'] as $entry)
                                @php($amountCell = $ledgerAmountPresentation($entry['entry_type'], $entry['amount']))
                                <tr>
                                    <td class="text-nowrap">{{ $entry['posted_at'] }}</td>
                                    <td>{{ ucfirst($entry['entry_type']) }}</td>
                                    <td class="text-end col-amount {{ $amountCell['class'] }}">{{ $amountCell['text'] }}</td>
                                    <td class="col-after-amount">{{ $entry['business_reference'] }}</td>
                                    <td>{{ $entry['source_system'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    @elseif($walletMissing)
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <p class="mb-2">No Radium Money wallet found for <strong>{{ $query }}</strong></p>
                <p class="text-muted small mb-3">{{ \App\Services\Finance\RadiumMoneyManualCreditService::WALLET_MISSING_MESSAGE }}</p>
                <button type="button" class="btn btn-sm btn-outline-primary" data-radium-missing-credit-toggle @if($showMissingWalletCredit) hidden @endif>
                    Request manual credit for this email
                </button>
                <div data-radium-missing-credit-panel @if(! $showMissingWalletCredit) hidden @endif class="mt-3 border-top pt-3">
                    @include('finance.radium-money.partials.manual-credit-form', [
                        'prefillEmail' => $prefillEmail,
                        'prefillPhone' => $prefillPhone,
                        'lockCustomerEmail' => true,
                        'reasonOptions' => $reasonOptions,
                    ])
                </div>
            </div>
        </div>
    @elseif($lookup !== null && $lookup['message'])
        <div class="alert alert-light border py-2 small mb-3">{{ $lookup['message'] }}</div>
    @endif

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-2 fw-semibold">Recent requests</div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 radium-money-table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Email</th>
                        <th class="text-end col-amount">Amount (₹)</th>
                        <th class="col-after-amount">Status</th>
                        <th>Reviewed by</th>
                        <th>Ledger</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($history as $row)
                        <tr>
                            <td class="text-nowrap">{{ $row->reviewed_at?->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</td>
                            <td>{{ $row->customer_email }}</td>
                            <td class="text-end col-amount">{{ $money((string) $row->amount) }}</td>
                            <td class="col-after-amount"><span class="badge text-bg-{{ $row->statusBadgeClass() }}">{{ ucfirst($row->status) }}</span></td>
                            <td>{{ $row->reviewedBy?->name }}</td>
                            <td>{{ $row->ledger_entry_id ? '#'.$row->ledger_entry_id : '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-muted">No reviewed requests yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($canReview)
        <div class="modal fade" id="radiumMoneyApproveModal" tabindex="-1" aria-labelledby="radiumMoneyApproveModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="#" id="radiumMoneyApproveForm">
                        @csrf
                        @if($query !== '')
                            <input type="hidden" name="customer" value="{{ $query }}">
                        @endif
                        <div class="modal-header py-2">
                            <h2 class="modal-title h6 mb-0" id="radiumMoneyApproveModalLabel">Confirm manual credit</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body py-3">
                            <dl class="row small mb-0 gy-2">
                                <dt class="col-sm-4 text-muted">Customer</dt>
                                <dd class="col-sm-8 mb-0" data-radium-approve-field="email"></dd>
                                <dt class="col-sm-4 text-muted">Credit amount</dt>
                                <dd class="col-sm-8 mb-0 fw-semibold" data-radium-approve-field="amount"></dd>
                                <dt class="col-sm-4 text-muted">Reason</dt>
                                <dd class="col-sm-8 mb-0" data-radium-approve-field="reason"></dd>
                                <dt class="col-sm-4 text-muted">Note</dt>
                                <dd class="col-sm-8 mb-0" data-radium-approve-field="note"></dd>
                                <dt class="col-sm-4 text-muted">Balance</dt>
                                <dd class="col-sm-8 mb-0 fw-semibold" data-radium-approve-field="balance"></dd>
                            </dl>
                        </div>
                        <div class="modal-footer py-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-sm btn-success">Confirm &amp; Credit</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
    <script>
        document.body.classList.add('radium-money-page');

        document.querySelectorAll('[data-radium-reject-toggle]').forEach((button) => {
            button.addEventListener('click', () => {
                const targetId = button.getAttribute('data-target');
                const panel = targetId ? document.getElementById(targetId) : null;
                if (panel) {
                    panel.hidden = false;
                    const input = panel.querySelector('input[name="rejection_reason"]');
                    if (input instanceof HTMLInputElement) {
                        input.focus();
                    }
                }
            });
        });

        document.querySelectorAll('[data-radium-reject-cancel]').forEach((button) => {
            button.addEventListener('click', () => {
                const targetId = button.getAttribute('data-target');
                const panel = targetId ? document.getElementById(targetId) : null;
                if (panel) {
                    panel.hidden = true;
                    const input = panel.querySelector('input[name="rejection_reason"]');
                    if (input instanceof HTMLInputElement) {
                        input.value = '';
                    }
                }
            });
        });

        const missingToggle = document.querySelector('[data-radium-missing-credit-toggle]');
        const missingPanel = document.querySelector('[data-radium-missing-credit-panel]');
        if (missingToggle && missingPanel) {
            missingToggle.addEventListener('click', () => {
                missingPanel.hidden = false;
                missingToggle.hidden = true;
                const amount = missingPanel.querySelector('#manual-credit-amount');
                if (amount instanceof HTMLInputElement) {
                    amount.focus();
                }
            });
        }

        const approveModalEl = document.getElementById('radiumMoneyApproveModal');
        if (approveModalEl) {
            const approveForm = document.getElementById('radiumMoneyApproveForm');
            const modal = window.bootstrap?.Modal ? new window.bootstrap.Modal(approveModalEl) : null;

            document.querySelectorAll('[data-radium-approve-open]').forEach((button) => {
                button.addEventListener('click', () => {
                    if (!approveForm || !modal) {
                        return;
                    }

                    approveForm.action = button.getAttribute('data-approve-url') ?? '#';

                    const setField = (name, value) => {
                        const node = approveModalEl.querySelector(`[data-radium-approve-field="${name}"]`);
                        if (node) {
                            node.textContent = value ?? '';
                        }
                    };

                    setField('email', button.getAttribute('data-customer-email'));
                    setField('amount', button.getAttribute('data-amount'));
                    setField('reason', button.getAttribute('data-reason'));
                    setField('note', button.getAttribute('data-note'));
                    setField(
                        'balance',
                        `${button.getAttribute('data-current-balance')} → ${button.getAttribute('data-new-balance')}`,
                    );

                    modal.show();
                });
            });
        }
    </script>
@endpush