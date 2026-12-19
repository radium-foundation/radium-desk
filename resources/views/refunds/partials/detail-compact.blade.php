@php
    $inDrawer = $inDrawer ?? false;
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
    $lifecycleCount = collect([$refund->reviewed_at, $refund->executed_at, $refund->revoked_at])->filter()->count();
    $remarkCount = ($timelineRemarks ?? collect())->count();
    $hardwareOrderContext = $hardwareOrderContext ?? false;
    $customerName = $refund->order?->customer_name;
@endphp

<div class="refund-compact">
    <header class="refund-compact-header">
        <div class="refund-compact-header__identity">
            <div class="refund-compact-header__title-row">
                <h1 class="refund-compact-ref mb-0">{{ $refund->reference_no }}</h1>
                @include('refunds.partials.status-badge', ['status' => $refund->status])
                <span class="refund-detail-amount-pill">₹{{ number_format($refund->displayAmount(), 2) }}</span>
            </div>
            <p class="refund-compact-header__meta mb-0">
                @if(filled($customerName))
                    <span>{{ $customerName }}</span>
                @endif
                @if($refund->order)
                    @if(filled($customerName))
                        <span aria-hidden="true">·</span>
                    @endif
                    <a href="{{ route('orders.show', $refund->order) }}">{{ $refund->order->order_id }}</a>
                @endif
                @if($refund->incident)
                    <span aria-hidden="true">·</span>
                    <a href="{{ route('incidents.show', $refund->incident) }}">{{ $refund->incident->display_reference }}</a>
                @endif
            </p>
        </div>
        @unless($inDrawer)
            <div class="refund-compact-header__actions">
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
        @endunless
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

    <section class="refund-detail-card refund-compact-overview">
        <div class="refund-detail-card-header">
            <h2 class="refund-detail-card-title mb-0">Overview &amp; Calculation</h2>
        </div>
        <div class="refund-detail-card-body">
            <dl class="refund-compact-grid mb-0">
                @if(filled($refund->reason))
                    <div class="refund-compact-grid__item refund-compact-grid__item--wide">
                        <dt>Reason</dt>
                        <dd>{!! nl2br(e($refund->reason)) !!}</dd>
                    </div>
                @endif
                <div class="refund-compact-grid__item">
                    <dt>Requested By</dt>
                    <dd>
                        {{ $refund->requester?->name ?? '—' }}
                        · {{ display_app_datetime_24($refund->created_at) }}
                    </dd>
                </div>
                @if($refund->customer_preferred_method)
                    <div class="refund-compact-grid__item">
                        <dt>Customer Preference</dt>
                        <dd>{{ $refund->customer_preferred_method->label() }}</dd>
                    </div>
                @endif
                @if($refund->approved_refund_method)
                    <div class="refund-compact-grid__item">
                        <dt>Approved Method</dt>
                        <dd>{{ $refund->approved_refund_method->label() }}</dd>
                    </div>
                @elseif($methodLabel)
                    <div class="refund-compact-grid__item">
                        <dt>Preferred Method</dt>
                        <dd>{{ $methodLabel }}</dd>
                    </div>
                @endif
                @if($refund->communication_channels)
                    <div class="refund-compact-grid__item">
                        <dt>Notify Channels</dt>
                        <dd>{{ implode(', ', $refund->communication_channels) }}</dd>
                    </div>
                @endif
                @if(filled($refund->requester_remarks))
                    <div class="refund-compact-grid__item refund-compact-grid__item--wide">
                        <dt>Requester Remarks</dt>
                        <dd>{!! nl2br(e($refund->requester_remarks)) !!}</dd>
                    </div>
                @endif
            </dl>

            <div class="refund-detail-divider" aria-hidden="true"></div>
            <h3 class="refund-detail-subsection-title">Calculation Summary</h3>
            <dl class="refund-compact-grid mb-0">
                <div class="refund-compact-grid__item">
                    <dt>Total Paid</dt>
                    <dd>₹{{ number_format($refund->total_paid_amount ?? 0, 2) }}</dd>
                </div>
                <div class="refund-compact-grid__item">
                    <dt>Maximum Refundable</dt>
                    <dd>₹{{ number_format($refund->maximum_refundable ?? 0, 2) }}</dd>
                </div>
                @if($alreadyRefunded > 0)
                    <div class="refund-compact-grid__item">
                        <dt>Already Refunded</dt>
                        <dd>₹{{ number_format($alreadyRefunded, 2) }}</dd>
                    </div>
                @endif
                @if($cancellationCharges > 0)
                    <div class="refund-compact-grid__item">
                        <dt>Cancellation Charges</dt>
                        <dd>₹{{ number_format($cancellationCharges, 2) }}</dd>
                    </div>
                @endif
                @if($gstOnCancellation > 0)
                    <div class="refund-compact-grid__item">
                        <dt>GST on Cancellation</dt>
                        <dd>₹{{ number_format($gstOnCancellation, 2) }}</dd>
                    </div>
                @endif
                @if($otherDeduction > 0)
                    <div class="refund-compact-grid__item">
                        <dt>Other Deduction</dt>
                        <dd>₹{{ number_format($otherDeduction, 2) }}</dd>
                    </div>
                @endif
                @if($totalDeduction > 0)
                    <div class="refund-compact-grid__item">
                        <dt>Total Deduction</dt>
                        <dd>₹{{ number_format($totalDeduction, 2) }}</dd>
                    </div>
                @elseif(! $hasLineDeduction)
                    <div class="refund-compact-grid__item">
                        <dt>Deductions</dt>
                        <dd>₹0.00 <span class="refund-detail-quiet-note">(Full refund)</span></dd>
                    </div>
                @endif
                <div class="refund-compact-grid__item">
                    <dt>Refund Amount</dt>
                    <dd class="fw-semibold">₹{{ number_format($refund->displayAmount(), 2) }}</dd>
                </div>
                @if(filled($profileLabel))
                    <div class="refund-compact-grid__item">
                        <dt>Profile</dt>
                        <dd>{{ $profileLabel }}</dd>
                    </div>
                @endif
                @if($refund->partial_difference_reason)
                    <div class="refund-compact-grid__item">
                        <dt>Difference Reason</dt>
                        <dd>{{ $refund->partial_difference_reason->label() }}</dd>
                    </div>
                @endif
            </dl>

            @if($refund->statutoryAdjustment)
                <div class="refund-detail-divider" aria-hidden="true"></div>
                <h3 class="refund-detail-subsection-title">Statutory Adjustment</h3>
                <dl class="refund-compact-grid mb-0">
                    <div class="refund-compact-grid__item">
                        <dt>Status</dt>
                        <dd class="text-capitalize">{{ str_replace('_', ' ', $refund->statutoryAdjustment->status->value) }}</dd>
                    </div>
                    @if($refund->statutoryAdjustment->statutoryInvoice)
                        <div class="refund-compact-grid__item">
                            <dt>Invoice</dt>
                            <dd>{{ $refund->statutoryAdjustment->statutoryInvoice->invoice_number }}</dd>
                        </div>
                    @endif
                    @if($refund->statutoryAdjustment->processed_at)
                        <div class="refund-compact-grid__item">
                            <dt>Processed</dt>
                            <dd>{{ display_app_datetime_24($refund->statutoryAdjustment->processed_at) }}</dd>
                        </div>
                    @endif
                    @if($refund->statutoryAdjustment->skip_reason)
                        <div class="refund-compact-grid__item">
                            <dt>Skip Reason</dt>
                            <dd>{{ str_replace('_', ' ', $refund->statutoryAdjustment->skip_reason) }}</dd>
                        </div>
                    @endif
                    @if($refund->statutoryAdjustment->failure_reason)
                        <div class="refund-compact-grid__item refund-compact-grid__item--wide">
                            <dt>Failure</dt>
                            <dd>{{ $refund->statutoryAdjustment->failure_reason }}</dd>
                        </div>
                    @endif
                </dl>
            @endif
        </div>
    </section>

    <div class="refund-compact-actions">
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
    </div>

    @if($hasLifecycle)
        <details class="refund-compact-disclosure">
            <summary>Lifecycle History @if($lifecycleCount) <span class="refund-compact-disclosure__count">({{ $lifecycleCount }})</span> @endif</summary>
            <div class="refund-compact-disclosure__body">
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
                                    @elseif(filled($refund->review_notes))
                                        <div class="refund-detail-kv-row">
                                            <dt>Review Notes</dt>
                                            <dd>{!! nl2br(e($refund->review_notes)) !!}</dd>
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
                                    @if(filled($refund->execution_reference_no))
                                        <div class="refund-detail-kv-row">
                                            <dt>Execution Reference</dt>
                                            <dd>{{ $refund->execution_reference_no }}</dd>
                                        </div>
                                    @endif
                                    @if(filled($refund->effectiveTransactionId()))
                                        <div class="refund-detail-kv-row">
                                            <dt>Transaction ID</dt>
                                            <dd>
                                                <code class="refund-detail-txn-id">{{ $refund->effectiveTransactionId() }}</code>
                                            </dd>
                                        </div>
                                    @endif
                                    @if(filled($refund->execution_remarks))
                                        <div class="refund-detail-kv-row">
                                            <dt>Execution Notes</dt>
                                            <dd>{!! nl2br(e($refund->execution_remarks)) !!}</dd>
                                        </div>
                                    @endif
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
                                    @if($refund->revoke_customer_outcome)
                                        <div class="refund-detail-kv-row">
                                            <dt>Customer Outcome</dt>
                                            <dd>{{ $refund->revoke_customer_outcome->label() }}</dd>
                                        </div>
                                    @endif
                                    @if(filled($refund->revoke_reason))
                                        <div class="refund-detail-kv-row">
                                            <dt>Revoke Reason</dt>
                                            <dd>{!! nl2br(e($refund->revoke_reason)) !!}</dd>
                                        </div>
                                    @endif
                                    @if(filled($refund->revoke_wallet_reversal_reference))
                                        <div class="refund-detail-kv-row">
                                            <dt>Wallet Reversal Ref</dt>
                                            <dd>{{ $refund->revoke_wallet_reversal_reference }}</dd>
                                        </div>
                                    @endif
                                    @if(filled($refund->revoke_wallet_reversal_transaction_id))
                                        <div class="refund-detail-kv-row">
                                            <dt>Wallet Reversal Txn</dt>
                                            <dd>{{ $refund->revoke_wallet_reversal_transaction_id }}</dd>
                                        </div>
                                    @endif
                                </dl>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </details>
    @endif

    @if($hardwareOrderContext && $refund->order)
        <details class="refund-compact-disclosure">
            <summary>Hardware Order Context</summary>
            <div class="refund-compact-disclosure__body">
                <dl class="refund-compact-grid mb-0">
                    <div class="refund-compact-grid__item">
                        <dt>Order ID</dt>
                        <dd>
                            <a href="{{ route('orders.show', $refund->order) }}">{{ $refund->order->order_id }}</a>
                        </dd>
                    </div>
                    @if(filled($refund->order->product_name) || filled($refund->order->device_model))
                        <div class="refund-compact-grid__item">
                            <dt>Product</dt>
                            <dd>{{ $refund->order->product_name }}@if(filled($refund->order->device_model)) ({{ $refund->order->device_model }})@endif</dd>
                        </div>
                    @endif
                    <div class="refund-compact-grid__item">
                        <dt>Serial Number</dt>
                        <dd>{{ filled($refund->order->serial_number) ? $refund->order->serial_number : 'Missing' }}</dd>
                    </div>
                    @if($refund->returnExchangeCase)
                        <div class="refund-compact-grid__item">
                            <dt>Return Case</dt>
                            <dd>
                                <a href="{{ route('return-cases.show', $refund->returnExchangeCase) }}">{{ $refund->returnExchangeCase->case_no }}</a>
                            </dd>
                        </div>
                    @endif
                </dl>
            </div>
        </details>
    @endif

    <details class="refund-compact-disclosure">
        <summary>Remarks @if($remarkCount) <span class="refund-compact-disclosure__count">({{ $remarkCount }})</span> @endif</summary>
        <div class="refund-compact-disclosure__body refund-compact-remarks">
            @include('remarks.partials.panel', [
                'remarkable' => $refund,
                'timelineRemarks' => $timelineRemarks,
                'showContextBadge' => false,
            ])
        </div>
    </details>
</div>
