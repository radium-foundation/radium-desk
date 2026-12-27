@extends('layouts.app')

@section('title', 'Hardware fulfilment')

@section('content')
    @include('commerce.partials.list-polish-styles')

    @php
        $queue = $queue ?? 'work';
        $summary = $awaitingSummary;
        $work = $workSummary;
    @endphp

    <div class="commerce-list-page">
    @include('commerce.partials.workspace-nav', ['active' => 'hardware'])

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h1 class="commerce-list-title mb-0">Hardware Operations</h1>
            <details class="small text-muted">
                <summary class="btn btn-link btn-sm text-muted text-decoration-none p-0">Info</summary>
                <p class="mb-0 mt-1" style="max-width: 42rem;">
                    Work Queue is the single operational list: pending RDE hardware from 5 September 2026 through now, plus every existing fulfilment.
                    Process one order at a time. This page does not create fulfilments, serials, invoices, shipments, AWBs, pickups, or manifests.
                </p>
            </details>
        </div>
        <div class="btn-group btn-group-sm" role="tablist" aria-label="Hardware queues">
            <a @class(['btn', $queue === 'work' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ route('inventory.hardware-fulfilments.index', ['queue' => 'work']) }}">
                Work Queue
                <span class="badge text-bg-light text-dark ms-1">{{ $work->qualifying + $work->blockedReview }}</span>
            </a>
            <a @class(['btn', $queue === 'open' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ route('inventory.hardware-fulfilments.index', ['queue' => 'open']) }}">
                Open Fulfilments
                <span class="badge text-bg-light text-dark ms-1">{{ $summary->withFulfilment }}</span>
            </a>
            <a @class(['btn', $queue === 'awaiting' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ route('inventory.hardware-fulfilments.index', ['queue' => 'awaiting']) }}">
                Awaiting Fulfilment
                <span class="badge text-bg-light text-dark ms-1">{{ $summary->reviewCandidates }}</span>
            </a>
        </div>
    </div>

    @if($queue === 'work')
        @php
            $sectionCounts = $work->sectionCounts ?? [];
            $activeSection = $filters['section'] ?? '';
        @endphp
        <div class="commerce-summary-strip d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="fw-semibold">Active date range (IST): {{ $work->fromIst }} → {{ $work->toIst }}</span>
            <span class="text-muted">Qualifying {{ $work->qualifying }} · Review {{ $work->blockedReview }} · Excluded {{ $work->excluded }} · RIN {{ $work->rinVisible }}</span>
            <details class="small text-muted ms-auto">
                <summary>Details</summary>
                <p class="mb-1 mt-1">
                    Existing fulfilments are always listed, including in-progress orders such as RDE318421.
                    Support orders without a fulfilment use Desk <code>orders.created_at</code> in this window.
                </p>
                <p class="mb-0">
                    Qualifying: {{ $work->qualifying }}
                    · Blocked / review: {{ $work->blockedReview }}
                    · Excluded from this list: {{ $work->excluded }}
                    (unpaid {{ $work->excludedUnpaid }}, already completed on Desk {{ $work->excludedCompleted }})
                    · RIN in Exceptions: {{ $work->rinVisible }}
                </p>
            </details>
        </div>

        <div class="dashboard-case-filters dashboard-operation-queues hardware-ops-sections mb-3" role="tablist">
            <a @class(['dashboard-case-filter-chip', 'dashboard-case-filter-chip--primary', 'is-active' => $activeSection === ''])
               href="{{ route('inventory.hardware-fulfilments.index', array_filter(['queue' => 'work', 'from' => $filters['from'], 'to' => $filters['to'], 'order' => $filters['order'], 'payment' => $filters['payment'], 'stage' => $filters['stage']])) }}">
                <span class="dashboard-case-filter-chip__label">All</span>
                <span class="dashboard-case-filter-chip__count">({{ $work->qualifying + $work->blockedReview }})</span>
            </a>
            @foreach($sections as $section)
                <a @class([
                       'dashboard-case-filter-chip',
                       'dashboard-case-filter-chip--'.match($section) {
                           \App\Enums\HardwareOperationsSection::NeedsFulfilment => 'info',
                           \App\Enums\HardwareOperationsSection::InProgress => 'warning',
                           \App\Enums\HardwareOperationsSection::ReadyForPickup => 'primary',
                           \App\Enums\HardwareOperationsSection::Exceptions => 'danger',
                       },
                       'is-active' => $activeSection === $section->value,
                   ])
                   href="{{ route('inventory.hardware-fulfilments.index', array_filter(['queue' => 'work', 'section' => $section->value, 'from' => $filters['from'], 'to' => $filters['to'], 'order' => $filters['order'], 'payment' => $filters['payment'], 'stage' => $filters['stage']])) }}">
                    <span class="dashboard-case-filter-chip__label">{{ $section->label() }}</span>
                    <span class="dashboard-case-filter-chip__count">({{ $sectionCounts[$section->value] ?? 0 }})</span>
                </a>
            @endforeach
        </div>

        <form method="GET" action="{{ route('inventory.hardware-fulfilments.index') }}" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
            <input type="hidden" name="queue" value="work">
            <input type="hidden" name="section" value="{{ $filters['section'] }}">
            <input id="hf-work-order" type="search" name="order" value="{{ $filters['order'] }}" class="form-control form-control-sm" placeholder="RDE or RIN" aria-label="Order">
            <input id="hf-work-from" type="date" name="from" value="{{ $filters['from'] }}" class="form-control form-control-sm" aria-label="From (IST)">
            <input id="hf-work-to" type="date" name="to" value="{{ $filters['to'] }}" class="form-control form-control-sm" aria-label="To (IST)">
            <select id="hf-work-stage" name="stage" class="form-select form-select-sm" aria-label="Stage">
                <option value="">All stages</option>
                @foreach($stages as $stage)
                    <option value="{{ $stage->value }}" @selected($filters['stage'] === $stage->value)>{{ $stage->label() }}</option>
                @endforeach
            </select>
            <select id="hf-work-payment" name="payment" class="form-select form-select-sm" aria-label="Payment">
                <option value="">All</option>
                <option value="paid" @selected($filters['payment'] === 'paid')>Paid</option>
                <option value="unpaid" @selected($filters['payment'] === 'unpaid')>Unpaid / not verified</option>
            </select>
            <button type="submit" class="btn btn-outline-primary btn-sm">Filter</button>
        </form>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle dashboard-cases-table hardware-ops-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Source</th>
                            <th>Customer</th>
                            <th>Product</th>
                            <th>Payment</th>
                            <th>Serial</th>
                            <th>Invoice</th>
                            <th>Shipment</th>
                            <th>AWB</th>
                            <th>Stage</th>
                            <th>Next action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($workRows as $row)
                            <tr @class([
                                    'dashboard-case-row--clickable' => $row->customer360Url() !== null,
                                    'dashboard-case-row--pending' => ! $row->hasFulfilment,
                                ])
                                @if($row->customer360Url())
                                    data-hardware-ops-360="{{ $row->customer360Url() }}"
                                @endif>
                                <td class="fw-semibold font-monospace">
                                    {{ $row->sourceId }}
                                    <div class="small text-muted">{{ $row->orderDateIst }}</div>
                                </td>
                                <td><span class="badge rounded-pill bg-light text-dark">{{ $row->source }}</span></td>
                                <td>{{ $row->customer }}</td>
                                <td>
                                    {{ $row->product }}
                                    <div class="small text-muted font-monospace">{{ $row->sku }}</div>
                                </td>
                                <td>{{ $row->payment }}</td>
                                <td>
                                    @include('inventory.hardware-fulfilments.fragments.serial-summary', [
                                        'serials' => $row->allocatedSerials(),
                                        'expected' => $row->expectedSerialQuantity,
                                        'compact' => $row->serialDisplay(),
                                        'id' => 'hardware-work-serial-'.$row->sourceId,
                                    ])
                                </td>
                                <td>{{ $row->invoiceStatus }}</td>
                                <td>{{ $row->shipmentStatus }}</td>
                                <td class="font-monospace">{{ $row->awbStatus }}</td>
                                <td><span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis">{{ $row->operatorStatus() }}</span></td>
                                <td>
                                    @if($row->primaryUrl() && $row->mutatingAction)
                                        <a class="btn btn-sm btn-primary hardware-ops-next" href="{{ $row->primaryUrl() }}">{{ $row->nextAction }}</a>
                                    @elseif($row->primaryUrl())
                                        <a class="btn btn-sm btn-outline-primary hardware-ops-next" href="{{ $row->primaryUrl() }}">{{ $row->nextAction }}</a>
                                    @else
                                        {{ $row->nextAction }}
                                    @endif
                                    @if($row->blocker)
                                        <div class="small text-muted">{{ $row->blocker }}</div>
                                    @endif
                                    @if($row->openOrderUrl())
                                        <div class="small">
                                            <a href="{{ $row->openOrderUrl() }}">Open order</a>
                                            @if($row->customer360Url())
                                                <span class="text-muted">·</span>
                                                <a href="{{ $row->customer360Url() }}">Customer 360</a>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="text-muted">No hardware orders match this work-queue filter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">{{ $workRows->links() }}</div>
        @push('scripts')
            <script>
                document.querySelectorAll('[data-hardware-ops-360]').forEach((row) => {
                    row.addEventListener('click', (event) => {
                        if (event.target.closest('a, button, input, select, textarea')) {
                            return;
                        }
                        window.location.href = row.getAttribute('data-hardware-ops-360');
                    });
                });
            </script>
        @endpush
    @elseif($queue === 'awaiting')
        <div class="commerce-summary-strip commerce-summary-strip--amber d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="fw-semibold">Do not create fulfilments from this page.</span>
            <span>Open order to review &amp; escalate</span>
            <span class="ms-auto small">
                RDE {{ $summary->withoutFulfilment }}
                · Review {{ $summary->reviewCandidates }}
                · Frozen {{ $summary->frozen }}
                · HOLD {{ $summary->hold }}
                · Blocked {{ $summary->blocked }}
                · Historical {{ $summary->preCutoff }}
                · Completed {{ $summary->deskAlreadyCompleted }}
                · Unpaid {{ $summary->unpaid }}
                · RIN {{ $summary->rin }}
            </span>
            <details class="small w-100">
                <summary>Details</summary>
                <p class="mb-1 mt-1">Desk cannot confirm a Box physical line until a verified handoff is ingested. Open the order, review payment and product, then escalate a single eligible RDE for isolated ingest. Do not mass-ingest historical orders.</p>
                <p class="mb-0">
                    RDE without fulfilment: {{ $summary->withoutFulfilment }}
                    · Review candidates: {{ $summary->reviewCandidates }}
                    · Frozen: {{ $summary->frozen }}
                    · HOLD: {{ $summary->hold }}
                    · Blocked: {{ $summary->blocked }}
                    · Historical: {{ $summary->preCutoff }}
                    · Already completed on Desk: {{ $summary->deskAlreadyCompleted }}
                    · Unpaid: {{ $summary->unpaid }}
                    · RIN (not listed here): {{ $summary->rin }}
                </p>
            </details>
        </div>

        <form method="GET" action="{{ route('inventory.hardware-fulfilments.index') }}" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
            <input type="hidden" name="queue" value="awaiting">
            <input id="hf-awaiting-order" type="search" name="order" value="{{ $filters['order'] }}" class="form-control form-control-sm" placeholder="RDE source id" aria-label="Order">
            <select id="hf-awaiting-reason" name="awaiting_reason" class="form-select form-select-sm" aria-label="Reason">
                <option value="review" @selected($filters['awaiting_reason'] === 'review')>Review candidates</option>
                <option value="excluded" @selected($filters['awaiting_reason'] === 'excluded')>Frozen / HOLD / blocked</option>
                <option value="historical" @selected($filters['awaiting_reason'] === 'historical')>Historical / pre-cutoff</option>
                <option value="completed" @selected($filters['awaiting_reason'] === 'completed')>Already completed on Desk</option>
                <option value="unpaid" @selected($filters['awaiting_reason'] === 'unpaid')>Unpaid</option>
                <option value="all" @selected($filters['awaiting_reason'] === 'all')>All RDE without fulfilment</option>
            </select>
            <button type="submit" class="btn btn-outline-primary btn-sm">Filter</button>
        </form>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Payment</th>
                            <th>Created (IST)</th>
                            <th>Reason</th>
                            <th>Desk serial / transaction</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($awaiting as $row)
                            <tr>
                                <td class="fw-semibold font-monospace">{{ $row->order->order_id }}</td>
                                <td>
                                    <span @class([
                                        'badge rounded-pill',
                                        'bg-success-subtle text-success-emphasis' => $row->paid,
                                        'bg-secondary-subtle text-secondary-emphasis' => ! $row->paid,
                                    ])>{{ $row->paid ? 'Paid' : 'Unpaid' }}</span>
                                </td>
                                <td class="small text-muted">{{ $row->createdAtIst }}</td>
                                <td>
                                    {{ $row->reason->label() }}
                                    <div class="small text-muted">{{ $row->reason->operatorNote() }}</div>
                                </td>
                                <td>
                                    @if($row->hasSupportSerial)
                                        Serial on order
                                    @elseif($row->transactionLocked)
                                        Transaction locked
                                    @else
                                        None
                                    @endif
                                </td>
                                <td class="text-end">
                                    <a href="{{ $row->orderUrl() }}">Open order</a>
                                    <span class="text-muted">·</span>
                                    <a href="{{ $row->customer360Url() }}">Customer 360</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-muted">No RDE orders match this awaiting-fulfilment filter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">{{ $awaiting->links() }}</div>
    @else
        <div class="commerce-summary-strip mb-3 text-muted">
            This list shows only Hardware Fulfilment records. It is not every RDE hardware order.
            Use Work Queue for the operational sequence, or Awaiting Fulfilment to review orders that still need ingest.
        </div>

        @php
            $openCounts = $openShipmentCounts ?? [];
            $activeShipment = $filters['shipment_status'] ?? '';
            $openChipBase = array_filter([
                'queue' => 'open',
                'order' => $filters['order'] ?? '',
                'serial' => $filters['serial'] ?? '',
                'branch_id' => $filters['branch_id'] ?? null,
                'state' => $filters['state'] ?? '',
            ], static fn ($value): bool => $value !== null && $value !== '');
            $activeAssignee = ($showAssigneeFilter ?? false) ? ($filters['assignee_id'] ?? '') : '';
            $assigneePreserve = $activeAssignee !== '' ? ['assignee_id' => $activeAssignee] : [];
            $activeWaitingReason = ($showWaitingReasonFilter ?? false) ? ($filters['waiting_reason'] ?? '') : '';
            $waitingReasonPreserve = $activeWaitingReason !== '' ? ['waiting_reason' => $activeWaitingReason] : [];
        @endphp
        @if($showAssigneeFilter ?? false)
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="commerce-chip-label">Assignee</span>
                <div class="dashboard-case-filters dashboard-operation-queues hardware-ops-sections mb-0" role="tablist" aria-label="Open fulfilments assignee filters">
                    @foreach($assigneeChips ?? [] as $chip)
                        @php
                            $assigneeChipParams = array_merge(
                                $openChipBase,
                                array_filter([
                                    'shipment_status' => $filters['shipment_status'] ?? '',
                                ], static fn ($value): bool => $value !== ''),
                                $waitingReasonPreserve,
                                $chip['key'] !== '' ? ['assignee_id' => $chip['key']] : [],
                            );
                        @endphp
                        <a @class([
                               'dashboard-case-filter-chip',
                               'dashboard-case-filter-chip--secondary',
                               'is-active' => $activeAssignee === $chip['key'],
                           ])
                           href="{{ route('inventory.hardware-fulfilments.index', $assigneeChipParams) }}">
                            <span class="dashboard-case-filter-chip__label">{{ $chip['label'] }}</span>
                            <span class="dashboard-case-filter-chip__count">({{ $chip['count'] }})</span>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
        @if($showWaitingReasonFilter ?? false)
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="commerce-chip-label">Reason</span>
                <div class="dashboard-case-filters dashboard-operation-queues hardware-ops-sections mb-0" role="tablist" aria-label="Open fulfilments waiting reason filters">
                    @foreach($waitingReasonChips ?? [] as $chip)
                        @php
                            $waitingChipParams = array_merge(
                                $openChipBase,
                                array_filter([
                                    'shipment_status' => $filters['shipment_status'] ?? '',
                                ], static fn ($value): bool => $value !== ''),
                                $assigneePreserve,
                                $chip['key'] !== '' ? ['waiting_reason' => $chip['key']] : [],
                            );
                        @endphp
                        <a @class([
                               'dashboard-case-filter-chip',
                               'dashboard-case-filter-chip--'.$chip['tone'],
                               'is-active' => $activeWaitingReason === $chip['key'],
                           ])
                           href="{{ route('inventory.hardware-fulfilments.index', $waitingChipParams) }}">
                            <span class="dashboard-case-filter-chip__label">{{ $chip['label'] }}</span>
                            <span class="dashboard-case-filter-chip__count">({{ $chip['count'] }})</span>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="commerce-chip-label">Shipping</span>
            <div class="dashboard-case-filters dashboard-operation-queues hardware-ops-sections mb-0" role="tablist" aria-label="Open fulfilments shipping filters">
                @foreach([
                    ['key' => '', 'label' => 'All open', 'tone' => 'primary'],
                    ['key' => 'ready', 'label' => 'Invoice issued, not shipped', 'tone' => 'warning'],
                    ['key' => 'not_created', 'label' => 'No shipment', 'tone' => 'info'],
                    ['key' => 'created', 'label' => 'Created, no AWB', 'tone' => 'info'],
                    ['key' => 'awb', 'label' => 'AWB assigned', 'tone' => 'success'],
                ] as $chip)
                    <a @class([
                           'dashboard-case-filter-chip',
                           'dashboard-case-filter-chip--'.$chip['tone'],
                           'is-active' => $activeShipment === $chip['key'],
                       ])
                       href="{{ route('inventory.hardware-fulfilments.index', array_merge($openChipBase, $assigneePreserve, $waitingReasonPreserve, $chip['key'] === '' ? [] : ['shipment_status' => $chip['key']])) }}">
                        <span class="dashboard-case-filter-chip__label">{{ $chip['label'] }}</span>
                        <span class="dashboard-case-filter-chip__count">({{ $openCounts[$chip['key']] ?? 0 }})</span>
                    </a>
                @endforeach
            </div>
        </div>

        <form method="GET" action="{{ route('inventory.hardware-fulfilments.index') }}" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
            <input type="hidden" name="queue" value="open">
            @if($showAssigneeFilter ?? false)
                <input type="hidden" name="assignee_id" value="{{ $filters['assignee_id'] ?? '' }}">
            @endif
            @if($showWaitingReasonFilter ?? false)
                <input type="hidden" name="waiting_reason" value="{{ $filters['waiting_reason'] ?? '' }}">
            @endif
            <input id="hf-filter-order" type="search" name="order" value="{{ $filters['order'] }}" class="form-control form-control-sm" placeholder="Order or source id" aria-label="Order">
            <input id="hf-filter-serial" type="search" name="serial" value="{{ $filters['serial'] }}" class="form-control form-control-sm" placeholder="Serial" aria-label="Serial">
            <select id="hf-filter-state" name="state" class="form-select form-select-sm" aria-label="Fulfilment state">
                <option value="">Open queue</option>
                @foreach($states as $state)
                    <option value="{{ $state->value }}" @selected($filters['state'] === $state->value)>{{ strtoupper(str_replace('_', ' ', $state->value)) }}</option>
                @endforeach
            </select>
            <select id="hf-filter-branch" name="branch_id" class="form-select form-select-sm" aria-label="Branch">
                <option value="">All branches</option>
                @foreach($branches as $branch)
                    <option value="{{ $branch->id }}" @selected((string) $filters['branch_id'] === (string) $branch->id)>{{ $branch->codeLabel() }}</option>
                @endforeach
            </select>
            <select id="hf-filter-shipment" name="shipment_status" class="form-select form-select-sm" aria-label="Shipment / readiness">
                <option value="">All</option>
                <option value="ready" @selected($filters['shipment_status'] === 'ready')>Invoice issued, not shipped</option>
                <option value="not_created" @selected($filters['shipment_status'] === 'not_created')>No shipment</option>
                <option value="created" @selected($filters['shipment_status'] === 'created')>Created, no AWB</option>
                <option value="awb" @selected($filters['shipment_status'] === 'awb')>AWB assigned</option>
            </select>
            <button type="submit" class="btn btn-outline-primary btn-sm">Filter</button>
        </form>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Commerce</th>
                            <th>Status</th>
                            <th>Physical branch</th>
                            <th>Shipment</th>
                            @if($showAssigneeFilter ?? false)
                                <th>Assignee</th>
                            @endif
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($fulfilments as $fulfilment)
                            <tr>
                                <td class="fw-semibold font-monospace">{{ $fulfilment->source_id }}</td>
                                <td class="font-monospace">{{ $fulfilment->commerceOrder?->order_no ?? '—' }}</td>
                                <td><span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis">{{ strtoupper(str_replace('_', ' ', $fulfilment->state?->value ?? '')) }}</span></td>
                                <td>{{ $fulfilment->fulfilmentBranch?->codeLabel() ?? 'Unset' }}</td>
                                <td class="font-monospace">
                                    @if($fulfilment->awb)
                                        AWB {{ $fulfilment->awb }}
                                    @elseif($fulfilment->shipment_id)
                                        Created
                                    @else
                                        Not created
                                    @endif
                                </td>
                                @if($showAssigneeFilter ?? false)
                                    <td>
                                        @php
                                            $assigneeId = $fulfilment->open_case_assignee_id ?? null;
                                        @endphp
                                        {{ $assigneeId ? ($assigneeLabels[$assigneeId] ?? '—') : 'Unassigned' }}
                                    </td>
                                @endif
                                <td class="text-end">
                                    <a class="btn btn-sm btn-outline-primary hardware-ops-next" href="{{ route('inventory.hardware-fulfilments.show', $fulfilment) }}">
                                        {{ $fulfilment->state?->value === 'ready_for_fulfilment' ? 'Allocate serial' : 'Open' }}
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ ($showAssigneeFilter ?? false) ? 7 : 6 }}" class="text-muted">No open hardware fulfilments. This is not every hardware order — use Work Queue or Awaiting Fulfilment.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">{{ $fulfilments->links() }}</div>
    @endif
    </div>
@endsection
