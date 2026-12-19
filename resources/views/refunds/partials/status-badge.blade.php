@props(['status'])

@php
    $tone = match ($status) {
        \App\Enums\RefundStatus::Pending => 'warning',
        \App\Enums\RefundStatus::PendingExecution => 'info',
        \App\Enums\RefundStatus::Completed, \App\Enums\RefundStatus::Closed, \App\Enums\RefundStatus::Approved => 'success',
        \App\Enums\RefundStatus::Revoked => 'neutral',
        \App\Enums\RefundStatus::Rejected => 'danger',
        default => 'neutral',
    };
@endphp

<span class="refund-status-pill refund-status-pill--{{ $tone }}">
    {{ $status->label() }}
</span>
