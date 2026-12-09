@php
    $tone = in_array($status, ['paid', 'partial', 'unpaid'], true) ? $status : 'unpaid';
    $paidAmount = (float) $paid;
    $totalAmount = (float) $total;
    $format = fn (float $amount): string => '₹'.number_format($amount, 2, '.', ',');
    $label = match ($tone) {
        'paid' => 'Paid ('.$format($paidAmount).' / '.$format($totalAmount).')',
        'partial' => 'Partial Paid ('.$format($paidAmount).' / '.$format($totalAmount).')',
        default => 'Unpaid ('.$format(0).' / '.$format($totalAmount).')',
    };
@endphp
<span class="finance-pay-dot finance-pay-dot--{{ $tone }}" title="{{ $label }}" aria-label="{{ $label }}"></span>
