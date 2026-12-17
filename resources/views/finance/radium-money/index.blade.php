@extends('layouts.app')

@section('title', 'Radium Money')

@section('content')
    @php
        $money = fn (?string $amount): string => '₹'.number_format((float) ($amount ?? '0'), 2, '.', ',');
        $prefillEmail = old('customer_email', $lookup['email'] ?? '');
        $prefillPhone = old('customer_phone', $lookup['phone'] ?? '');
    @endphp

    <div class="d-flex align-items-center gap-2 mb-3">
        <x-icons.radium-money width="20" height="20" />
        <h1 class="h4 mb-0">Radium Money</h1>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'radium_money'])

    @if($pending->isNotEmpty())
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-2">
                <span class="fw-semibold">Pending approvals</span>
                <span class="badge text-bg-warning ms-1">{{ $pending->count() }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Email</th>
                            <th class="text-end">Amount (₹)</th>
                            <th>Reason &amp; ref</th>
                            <th>Requested by</th>
                            @if($canReview)
                                <th>Review</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pending as $row)
                            <tr>
                                <td>
                                    <div>{{ $row->customer_email }}</div>
                                    @if($row->customer_phone)
                                        <div class="text-muted small">{{ $row->customer_phone }}</div>
                                    @endif
                                </td>
                                <td class="text-end fw-semibold">{{ $money((string) $row->amount) }}</td>
                                <td>
                                    <div>{{ $row->reasonLabel() }}</div>
                                    <div class="text-muted small">{{ $row->reason_note }}</div>
                                    @if($row->business_reference)
                                        <div class="small">{{ $row->business_reference }}</div>
                                    @endif
                                </td>
                                <td>{{ $row->requestedBy?->name }}</td>
                                @if($canReview)
                                    <td style="min-width: 16rem;">
                                        <form method="POST" action="{{ route('finance.radium-money.requests.approve', $row) }}" class="d-inline" onsubmit="return confirm('Approve and credit this wallet?')">
                                            @csrf
                                            @if($query !== '')
                                                <input type="hidden" name="q" value="{{ $query }}">
                                            @endif
                                            <button type="submit" class="btn btn-sm btn-success">Approve &amp; Credit</button>
                                        </form>
                                        <form method="POST" action="{{ route('finance.radium-money.requests.reject', $row) }}" class="d-flex gap-1 mt-1">
                                            @csrf
                                            @if($query !== '')
                                                <input type="hidden" name="q" value="{{ $query }}">
                                            @endif
                                            <input type="text" name="rejection_reason" class="form-control form-control-sm" placeholder="Rejection reason" required maxlength="5000">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white py-2 fw-semibold">Customer lookup &amp; manual credit</div>
        <div class="card-body">
            <form method="GET" action="{{ route('finance.radium-money.index') }}" class="d-flex flex-wrap gap-2 mb-3">
                <div class="flex-grow-1" style="min-width: 16rem;">
                    <label class="form-label small text-muted mb-1" for="radium-money-q">Customer email, phone, or wallet ID</label>
                    <input id="radium-money-q" type="search" name="q" class="form-control form-control-sm" value="{{ $query }}" placeholder="name@example.com">
                </div>
                <div class="align-self-end">
                    <button class="btn btn-sm btn-outline-secondary">Search</button>
                </div>
            </form>

            @if($lookup !== null)
                @if($lookup['state'] === 'found')
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="fw-semibold">{{ $money($lookup['available_balance']) }}</span>
                        <span class="text-muted small">available · reserved {{ $money($lookup['reserved_balance']) }}</span>
                        @if($lookup['radiumbox_linked'])
                            <span class="badge text-bg-success">radiumbox.com · Linked</span>
                        @else
                            <span class="badge text-bg-secondary">radiumbox.com · Not linked yet</span>
                        @endif
                    </div>
                    @if($lookup['account_links'] !== [])
                        <div class="d-flex flex-wrap gap-1 mb-2">
                            @foreach($lookup['account_links'] as $link)
                                <span class="badge text-bg-light border">{{ $link['label'] }}</span>
                            @endforeach
                        </div>
                    @endif
                    @if($lookup['entries'] === [])
                        <p class="text-muted small mb-3">No ledger entries yet.</p>
                    @else
                        <div class="table-responsive mb-3">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>When</th>
                                        <th>Type</th>
                                        <th class="text-end">Amount</th>
                                        <th>Reference</th>
                                        <th>Source</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($lookup['entries'] as $entry)
                                        <tr>
                                            <td class="text-nowrap">{{ $entry['posted_at'] }}</td>
                                            <td>{{ ucfirst($entry['entry_type']) }}</td>
                                            <td class="text-end">{{ $money($entry['amount']) }}</td>
                                            <td>{{ $entry['business_reference'] }}</td>
                                            <td>{{ $entry['source_system'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @elseif($lookup['message'])
                    <div class="alert alert-light border py-2 small mb-3">{{ $lookup['message'] }}</div>
                @endif
            @endif

            <form method="POST" action="{{ route('finance.radium-money.requests.store') }}" class="row g-2">
                @csrf
                <div class="col-md-6">
                    <label class="form-label small text-muted mb-1" for="manual-credit-email">Customer email</label>
                    <input id="manual-credit-email" type="email" name="customer_email" class="form-control form-control-sm @error('customer_email') is-invalid @enderror" value="{{ $prefillEmail }}" required maxlength="191">
                    @error('customer_email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted mb-1" for="manual-credit-phone">Phone</label>
                    <input id="manual-credit-phone" type="text" name="customer_phone" class="form-control form-control-sm @error('customer_phone') is-invalid @enderror" value="{{ $prefillPhone }}" maxlength="32">
                    @error('customer_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted mb-1" for="manual-credit-amount">Amount (₹)</label>
                    <input id="manual-credit-amount" type="number" name="amount" class="form-control form-control-sm @error('amount') is-invalid @enderror" value="{{ old('amount') }}" min="1" max="100000" step="0.01" required>
                    @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small text-muted mb-1" for="manual-credit-category">Reason</label>
                    <select id="manual-credit-category" name="reason_category" class="form-select form-select-sm @error('reason_category') is-invalid @enderror" required>
                        <option value="">Select</option>
                        @foreach($reasonOptions as $value => $label)
                            <option value="{{ $value }}" @selected(old('reason_category') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('reason_category')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small text-muted mb-1" for="manual-credit-reference">Business reference</label>
                    <input id="manual-credit-reference" type="text" name="business_reference" class="form-control form-control-sm @error('business_reference') is-invalid @enderror" value="{{ old('business_reference') }}" maxlength="191" placeholder="SC24924 or order ID">
                    @error('business_reference')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-8">
                    <label class="form-label small text-muted mb-1" for="manual-credit-note">Note</label>
                    <input id="manual-credit-note" type="text" name="reason_note" class="form-control form-control-sm @error('reason_note') is-invalid @enderror" value="{{ old('reason_note') }}" required maxlength="5000" placeholder="Why this credit is needed">
                    @error('reason_note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button class="btn btn-sm btn-primary">Request manual credit</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-2 fw-semibold">Recent requests</div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Email</th>
                        <th class="text-end">Amount (₹)</th>
                        <th>Status</th>
                        <th>Reviewed by</th>
                        <th>Ledger</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($history as $row)
                        <tr>
                            <td class="text-nowrap">{{ $row->reviewed_at?->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</td>
                            <td>{{ $row->customer_email }}</td>
                            <td class="text-end">{{ $money((string) $row->amount) }}</td>
                            <td><span class="badge text-bg-{{ $row->statusBadgeClass() }}">{{ ucfirst($row->status) }}</span></td>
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
@endsection
