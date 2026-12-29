@php
    $lastPayment = is_array($healthCard['last_payment'] ?? null) ? $healthCard['last_payment'] : null;
    $paymentAmount = null;
    $paymentMethod = null;
    if (is_array($lastPayment) && filled($lastPayment['label'] ?? null)) {
        $paymentParts = array_map('trim', explode('·', (string) $lastPayment['label'], 2));
        $paymentAmount = $paymentParts[0] ?? null;
        $paymentMethod = $paymentParts[1] ?? null;
    }
    $refunds = $incident->refundRequests ?? collect();
@endphp

<div class="c360-v2-payment" data-c360-v2-payment>
    @if(filled($paymentAmount) || filled($paymentMethod))
        <p class="c360-v2-payment-summary mb-2">
            @if(filled($paymentAmount))
                <span data-c360-v2-payment-amount>{{ $paymentAmount }}</span>
            @endif
            @if(filled($paymentMethod))
                <span data-c360-v2-payment-method>{{ $paymentMethod }}</span>
            @endif
            <span class="c360-paid-mark" title="Paid" aria-label="Paid">P</span>
        </p>
    @endif

    <p class="c360-stitch-refund-summary mb-0">
        Refunds:
        @if($refunds->isEmpty())
            <span>None</span>
        @endif
    </p>
    @if($refunds->isNotEmpty())
        <ul class="c360-v2-refund-list" data-c360-v2-refunds>
            @foreach($refunds as $refund)
                @php
                    $verificationReference = $refund->sanitizedVerificationReference();
                @endphp
                <li data-c360-v2-refund-row>
                    <span>{{ $refund->reference_no }}</span>
                    <span>₹{{ number_format($refund->displayAmount(), 2) }}</span>
                    <span>{{ $refund->agentFacingRefundMethodLabel() }}</span>
                    <span>{{ $refund->status?->label() ?? $refund->status }}</span>
                    @if(filled($verificationReference))
                        <span class="c360-stitch-muted">Ref: {{ $verificationReference }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
