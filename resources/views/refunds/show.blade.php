@extends('layouts.app')

@section('title', $refund->reference_no)

@section('content')
    @php
        $methodLabel = $refund->approved_refund_method?->label() ?? $refund->customer_preferred_method?->label();
        $alreadyRefunded = (float) ($refund->already_refunded_amount ?? 0);
        $cancellationCharges = (float) ($refund->cancellation_charges ?? 0);
        $gstOnCancellation = (float) ($refund->gst_on_cancellation ?? 0);
        $otherDeduction = (float) ($refund->other_deduction ?? 0);
        $totalDeduction = (float) ($refund->total_deduction ?? 0);
        $hasLineDeduction = $alreadyRefunded > 0
            || $cancellationCharges > 0
            || $gstOnCancellation > 0
            || $otherDeduction > 0
            || $totalDeduction > 0;
        $profileLabel = $refund->deduction_profile_key?->label();
        $hasLifecycle = $refund->reviewed_at || $refund->executed_at || $refund->revoked_at;
    @endphp

    <div class="refund-detail-shell">
        <header class="refund-detail-header">
            <div class="refund-detail-header-main">
                <nav aria-label="breadcrumb" class="refund-detail-breadcrumb">
                    <ol class="breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="{{ route('refunds.index') }}">Refunds</a></li>
                        <li class="breadcrumb-item active" aria-current="page">{{ $refund->reference_no }}</li>
                    </ol>
                </nav>
                <div class="refund-detail-title-row">
                    <h1 class="h4 fw-semibold mb-0">{{ $refund->reference_no }}</h1>
                    @include('refunds.partials.status-badge', ['status' => $refund->status])
                    <span class="refund-detail-amount-pill">₹{{ number_format($refund->displayAmount(), 2) }}</span>
                    @if($methodLabel)
                        <span class="refund-detail-method-badge">{{ $methodLabel }}</span>
                    @endif
                </div>
                <p class="refund-detail-subline mb-0">
                    Requested by {{ $refund->requester?->name ?? '—' }}
                    · {{ display_app_datetime_24($refund->created_at) }}
                </p>
            </div>
            <div class="refund-detail-header-actions">
                @can('delete', $refund)
                    <form method="POST" action="{{ route('refunds.destroy', $refund) }}"
                          onsubmit="return confirm('Are you sure you want to delete this refund request?');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm refund-detail-delete-btn">
                            <i class="bi bi-trash me-1"></i> Delete
                        </button>
                    </form>
                @endcan
            </div>
        </header>

        @if(filled($deskFirstCompletionRecoveryNotice ?? null))
            <div class="alert alert-warning border-0 shadow-sm refund-detail-alert" role="status">
                <strong>Desk-first recovery:</strong> {{ $deskFirstCompletionRecoveryNotice }}
            </div>
        @endif

        @if(filled($deskFirstRevocationRecoveryNotice ?? null))
            <div class="alert alert-warning border-0 shadow-sm refund-detail-alert" role="status">
                <strong>Desk-first revoke recovery:</strong> {{ $deskFirstRevocationRecoveryNotice }}
            </div>
        @endif

        @if(session('refund_completion_notice'))
            <div class="alert alert-warning border-0 shadow-sm refund-detail-alert" role="status">
                {{ session('refund_completion_notice') }}
            </div>
        @endif

        <div class="row g-3 refund-detail-grid">
            <div class="col-lg-7 refund-detail-primary">
                <div class="refund-detail-card mb-3">
                    <div class="refund-detail-card-header">
                        <h2 class="refund-detail-card-title mb-0">Overview &amp; Calculation</h2>
                    </div>
                    <div class="refund-detail-card-body">
                        <dl class="refund-detail-kv mb-0">
                            <div class="refund-detail-kv-row">
                                <dt>Customer Preference</dt>
                                <dd>{{ $refund->customer_preferred_method?->label() ?? '—' }}</dd>
                            </div>
                            <div class="refund-detail-kv-row">
                                <dt>Approved Method</dt>
                                <dd>{{ $refund->approved_refund_method?->label() ?? '—' }}</dd>
                            </div>
                            <div class="refund-detail-kv-row">
                                <dt>Reason</dt>
                                <dd>{!! nl2br(e($refund->reason)) !!}</dd>
                            </div>
                            @if(filled($refund->requester_remarks))
                                <div class="refund-detail-kv-row">
                                    <dt>Remarks</dt>
                                    <dd>{!! nl2br(e($refund->requester_remarks)) !!}</dd>
                                </div>
                            @endif
                            @if($refund->communication_channels)
                                <div class="refund-detail-kv-row">
                                    <dt>Notify Channels</dt>
                                    <dd>{{ implode(', ', $refund->communication_channels) }}</dd>
                                </div>
                            @endif
                        </dl>

                        <div class="refund-detail-divider" aria-hidden="true"></div>
                        <div class="refund-detail-calc">
                            <h3 class="refund-detail-subsection-title">Calculation Summary</h3>
                            <dl class="refund-detail-kv mb-0">
                                <div class="refund-detail-kv-row">
                                    <dt>Total Paid</dt>
                                    <dd>₹{{ number_format($refund->total_paid_amount ?? 0, 2) }}</dd>
                                </div>
                                <div class="refund-detail-kv-row">
                                    <dt>Maximum Refundable</dt>
                                    <dd>₹{{ number_format($refund->maximum_refundable ?? 0, 2) }}</dd>
                                </div>
                                @if($hasLineDeduction)
                                    @if($alreadyRefunded > 0)
                                        <div class="refund-detail-kv-row">
                                            <dt>Already Refunded</dt>
                                            <dd>₹{{ number_format($alreadyRefunded, 2) }}</dd>
                                        </div>
                                    @endif
                                    @if($cancellationCharges > 0)
                                        <div class="refund-detail-kv-row">
                                            <dt>Cancellation Charges</dt>
                                            <dd>₹{{ number_format($cancellationCharges, 2) }}</dd>
                                        </div>
                                    @endif
                                    @if($gstOnCancellation > 0)
                                        <div class="refund-detail-kv-row">
                                            <dt>GST on Cancellation</dt>
                                            <dd>₹{{ number_format($gstOnCancellation, 2) }}</dd>
                                        </div>
                                    @endif
                                    @if($otherDeduction > 0)
                                        <div class="refund-detail-kv-row">
                                            <dt>Other Deduction</dt>
                                            <dd>₹{{ number_format($otherDeduction, 2) }}</dd>
                                        </div>
                                    @endif
                                    @if($totalDeduction > 0)
                                        <div class="refund-detail-kv-row">
                                            <dt>Total Deduction</dt>
                                            <dd>₹{{ number_format($totalDeduction, 2) }}</dd>
                                        </div>
                                    @endif
                                @else
                                    <div class="refund-detail-kv-row refund-detail-kv-row--muted">
                                        <dt>Deductions</dt>
                                        <dd>₹0.00 <span class="refund-detail-quiet-note">(Full refund)</span></dd>
                                    </div>
                                @endif
                                <div class="refund-detail-kv-row refund-detail-kv-row--amount">
                                    <dt>Refund Amount</dt>
                                    <dd class="fw-semibold">₹{{ number_format($refund->displayAmount(), 2) }}</dd>
                                </div>
                                @if(filled($profileLabel))
                                    <div class="refund-detail-kv-row">
                                        <dt>Profile</dt>
                                        <dd>{{ $profileLabel }}</dd>
                                    </div>
                                @endif
                                @if($refund->partial_difference_reason)
                                    <div class="refund-detail-kv-row">
                                        <dt>Difference Reason</dt>
                                        <dd>{{ $refund->partial_difference_reason->label() }}</dd>
                                    </div>
                                @endif
                            </dl>
                        </div>
                    </div>
                </div>

                <div class="refund-detail-card mb-3">
                    <div class="refund-detail-card-header">
                        <h2 class="refund-detail-card-title mb-0">Order &amp; Case Context</h2>
                    </div>
                    <div class="refund-detail-card-body">
                        <div class="row g-4">
                            <div class="col-md-6">
                                <p class="refund-detail-micro-label mb-2">Order</p>
                                @if($refund->order)
                                    <dl class="refund-detail-kv mb-0">
                                        <div class="refund-detail-kv-row">
                                            <dt>Order ID</dt>
                                            <dd>
                                                <a href="{{ route('orders.show', $refund->order) }}">{{ $refund->order->order_id }}</a>
                                            </dd>
                                        </div>
                                        <div class="refund-detail-kv-row">
                                            <dt>Customer</dt>
                                            <dd>{{ $refund->order->customer_name ?: '—' }}</dd>
                                        </div>
                                        <div class="refund-detail-kv-row">
                                            <dt>Product</dt>
                                            <dd>{{ $refund->order->product_name }} ({{ $refund->order->device_model }})</dd>
                                        </div>
                                        <div class="refund-detail-kv-row">
                                            <dt>Serial Number</dt>
                                            <dd>{{ filled($refund->order->serial_number) ? $refund->order->serial_number : 'Missing' }}</dd>
                                        </div>
                                    </dl>
                                @else
                                    <p class="refund-detail-empty mb-0">No related order.</p>
                                @endif
                            </div>
                            <div class="col-md-6">
                                <p class="refund-detail-micro-label mb-2">{{ config('ui.service_case.singular') }}</p>
                                @if($refund->incident)
                                    <dl class="refund-detail-kv mb-0">
                                        <div class="refund-detail-kv-row">
                                            <dt>Reference</dt>
                                            <dd>
                                                <a href="{{ route('incidents.show', $refund->incident) }}">{{ $refund->incident->display_reference }}</a>
                                            </dd>
                                        </div>
                                        <div class="refund-detail-kv-row">
                                            <dt>Title</dt>
                                            <dd>{{ $refund->incident->title }}</dd>
                                        </div>
                                        <div class="refund-detail-kv-row">
                                            <dt>Status</dt>
                                            <dd>
                                                <span class="badge text-bg-secondary">{{ $refund->incident->status->label() }}</span>
                                            </dd>
                                        </div>
                                    </dl>
                                @else
                                    <p class="refund-detail-empty mb-0">No related service case.</p>
                                @endif
                            </div>
                            @if($refund->statutoryAdjustment)
                                <div class="col-12">
                                    <div class="refund-detail-statutory-inline">
                                        <p class="refund-detail-micro-label mb-2">Statutory Adjustment</p>
                                        <dl class="refund-detail-kv refund-detail-kv--inline mb-0">
                                            <div class="refund-detail-kv-row">
                                                <dt>Status</dt>
                                                <dd class="text-capitalize">{{ str_replace('_', ' ', $refund->statutoryAdjustment->status->value) }}</dd>
                                            </div>
                                            @if($refund->statutoryAdjustment->statutoryInvoice)
                                                <div class="refund-detail-kv-row">
                                                    <dt>Invoice</dt>
                                                    <dd>{{ $refund->statutoryAdjustment->statutoryInvoice->invoice_number }}</dd>
                                                </div>
                                            @endif
                                            @if($refund->statutoryAdjustment->processed_at)
                                                <div class="refund-detail-kv-row">
                                                    <dt>Processed</dt>
                                                    <dd>{{ display_app_datetime_24($refund->statutoryAdjustment->processed_at) }}</dd>
                                                </div>
                                            @endif
                                            @if($refund->statutoryAdjustment->skip_reason)
                                                <div class="refund-detail-kv-row">
                                                    <dt>Skip Reason</dt>
                                                    <dd>{{ str_replace('_', ' ', $refund->statutoryAdjustment->skip_reason) }}</dd>
                                                </div>
                                            @endif
                                            @if($refund->statutoryAdjustment->failure_reason)
                                                <div class="refund-detail-kv-row">
                                                    <dt>Failure</dt>
                                                    <dd>{{ $refund->statutoryAdjustment->failure_reason }}</dd>
                                                </div>
                                            @endif
                                        </dl>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                @if($hasLifecycle)
                    <div class="refund-detail-card mb-0">
                        <div class="refund-detail-card-header">
                            <h2 class="refund-detail-card-title mb-0">Lifecycle History</h2>
                        </div>
                        <div class="refund-detail-card-body">
                            <div class="refund-detail-timeline">
                                @if($refund->reviewed_at)
                                    <div class="refund-detail-timeline-step">
                                        <span class="refund-detail-timeline-dot" aria-hidden="true"></span>
                                        <div class="refund-detail-timeline-content">
                                            <h3 class="refund-detail-timeline-heading">Reviewed</h3>
                                            <p class="refund-detail-timeline-meta mb-2">
                                                {{ $refund->reviewer?->name ?? '—' }}
                                                · {{ display_app_datetime_24($refund->reviewed_at) }}
                                            </p>
                                            <dl class="refund-detail-kv mb-0">
                                                @if($refund->reject_reason || ($refund->status === \App\Enums\RefundStatus::Rejected && $refund->review_notes))
                                                    <div class="refund-detail-kv-row">
                                                        <dt>Reject Reason</dt>
                                                        <dd>{!! nl2br(e($refund->reject_reason ?: $refund->review_notes)) !!}</dd>
                                                    </div>
                                                @else
                                                    <div class="refund-detail-kv-row">
                                                        <dt>Review Notes</dt>
                                                        <dd>{!! nl2br(e($refund->review_notes ?: '—')) !!}</dd>
                                                    </div>
                                                @endif
                                            </dl>
                                        </div>
                                    </div>
                                @endif

                                @if($refund->executed_at)
                                    <div class="refund-detail-timeline-step">
                                        <span class="refund-detail-timeline-dot" aria-hidden="true"></span>
                                        <div class="refund-detail-timeline-content">
                                            <h3 class="refund-detail-timeline-heading">Executed</h3>
                                            <p class="refund-detail-timeline-meta mb-2">
                                                {{ $refund->executor?->name ?? '—' }}
                                                · {{ display_app_datetime_24($refund->executed_at) }}
                                            </p>
                                            <dl class="refund-detail-kv mb-0">
                                                <div class="refund-detail-kv-row">
                                                    <dt>Execution Reference</dt>
                                                    <dd>{{ $refund->execution_reference_no ?: '—' }}</dd>
                                                </div>
                                                <div class="refund-detail-kv-row">
                                                    <dt>Transaction ID</dt>
                                                    <dd>
                                                        <code class="refund-detail-txn-id">{{ $refund->effectiveTransactionId() ?: '—' }}</code>
                                                    </dd>
                                                </div>
                                                <div class="refund-detail-kv-row">
                                                    <dt>Execution Notes</dt>
                                                    <dd>{!! nl2br(e($refund->execution_remarks ?: '—')) !!}</dd>
                                                </div>
                                                @if($refund->closed_at)
                                                    <div class="refund-detail-kv-row">
                                                        <dt>Closed At</dt>
                                                        <dd>{{ display_app_datetime_24($refund->closed_at) }}</dd>
                                                    </div>
                                                @endif
                                            </dl>
                                        </div>
                                    </div>
                                @endif

                                @if($refund->revoked_at)
                                    <div class="refund-detail-timeline-step refund-detail-timeline-step--last">
                                        <span class="refund-detail-timeline-dot" aria-hidden="true"></span>
                                        <div class="refund-detail-timeline-content">
                                            <h3 class="refund-detail-timeline-heading">Revoked</h3>
                                            <p class="refund-detail-timeline-meta mb-2">
                                                {{ $refund->revoker?->name ?? '—' }}
                                                · {{ display_app_datetime_24($refund->revoked_at) }}
                                            </p>
                                            <dl class="refund-detail-kv mb-0">
                                                <div class="refund-detail-kv-row">
                                                    <dt>Customer Outcome</dt>
                                                    <dd>{{ $refund->revoke_customer_outcome?->label() ?? '—' }}</dd>
                                                </div>
                                                <div class="refund-detail-kv-row">
                                                    <dt>Revoke Reason</dt>
                                                    <dd>{!! nl2br(e($refund->revoke_reason ?: '—')) !!}</dd>
                                                </div>
                                                <div class="refund-detail-kv-row">
                                                    <dt>Wallet Reversal Ref</dt>
                                                    <dd>{{ $refund->revoke_wallet_reversal_reference ?: '—' }}</dd>
                                                </div>
                                                <div class="refund-detail-kv-row">
                                                    <dt>Wallet Reversal Txn</dt>
                                                    <dd>{{ $refund->revoke_wallet_reversal_transaction_id ?: '—' }}</dd>
                                                </div>
                                            </dl>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endif
            </div>

            <div class="col-lg-5 refund-detail-actions-col">
                @can('review', $refund)
                    @if($refund->status === \App\Enums\RefundStatus::Pending)
                        @include('refunds.partials.review-panel')
                    @endif
                @endcan

                @can('rerouteExecutionMethod', $refund)
                    @if($canRerouteExecutionMethod ?? false)
                        @include('refunds.partials.reroute-execution-panel', ['refund' => $refund])
                    @endif
                @endcan

                @can('execute', $refund)
                    @if($refund->status === \App\Enums\RefundStatus::PendingExecution)
                        @include('refunds.partials.execute-panel')
                    @endif
                @endcan

                @can('revoke', $refund)
                    @if($canRevokeRefund ?? false)
                        @include('refunds.partials.revoke-panel', ['refund' => $refund])
                    @endif
                @endcan

                @include('remarks.partials.panel', [
                    'remarkable' => $refund,
                    'timelineRemarks' => $timelineRemarks,
                    'showContextBadge' => false,
                ])
            </div>
        </div>
    </div>
@endsection

@push('vite')
    @vite('resources/js/pages/refunds.js')
@endpush