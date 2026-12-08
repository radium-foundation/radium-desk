@php
    /** @var \App\Services\Shipping\Data\ShiprocketWalletBalancePresentation|null $shiprocketBalance */
    $shiprocketBalance = $hardwareWorkspace['shiprocketBalance'] ?? null;
@endphp

@if(($hardwareWorkspace['shiprocket_balance_pending'] ?? false) && ! ($shiprocketBalance instanceof \App\Services\Shipping\Data\ShiprocketWalletBalancePresentation))
    <div class="dashboard-shiprocket-balance dashboard-shiprocket-balance--muted dashboard-shiprocket-balance--compact dashboard-shiprocket-balance--loading"
         role="status"
         aria-live="polite"
         aria-label="Shiprocket wallet balance"
         title="Shiprocket wallet balance"
         data-shiprocket-balance>
        <span class="dashboard-shiprocket-balance__pill">
            <span class="dashboard-shiprocket-balance__brand">SR</span>
            <span class="dashboard-shiprocket-balance__value">Loading…</span>
        </span>
    </div>
@elseif($shiprocketBalance instanceof \App\Services\Shipping\Data\ShiprocketWalletBalancePresentation)
    @php
        $toneClass = match ($shiprocketBalance->status->uiTone()) {
            'critical' => 'dashboard-shiprocket-balance--critical',
            'warning' => 'dashboard-shiprocket-balance--warning',
            'neutral' => 'dashboard-shiprocket-balance--neutral',
            default => 'dashboard-shiprocket-balance--muted',
        };
        $checkedMinutes = $shiprocketBalance->checkedMinutesAgo();
        $freshnessLabel = null;
        if ($shiprocketBalance->showsBalanceAmount() && $checkedMinutes !== null) {
            $freshnessLabel = 'Checked '.($checkedMinutes === 0 ? 'just now' : $checkedMinutes.' min ago');
        } elseif ($shiprocketBalance->status === \App\Enums\ShiprocketWalletBalanceStatus::AuthError) {
            $freshnessLabel = 'Authentication failed';
        } elseif ($shiprocketBalance->status === \App\Enums\ShiprocketWalletBalanceStatus::ProviderError) {
            $freshnessLabel = 'Provider unavailable';
        } else {
            $freshnessLabel = 'Balance unavailable';
        }
        if ($shiprocketBalance->isStale) {
            $freshnessLabel = trim(($freshnessLabel ?? '').' · Stale data');
        }
    @endphp
    <div @class([
        'dashboard-shiprocket-balance',
        'dashboard-shiprocket-balance--compact',
        $toneClass,
        'dashboard-shiprocket-balance--stale' => $shiprocketBalance->isStale,
    ])
         role="status"
         aria-live="polite"
         aria-label="Shiprocket wallet balance"
         title="Shiprocket wallet balance"
         data-shiprocket-balance>
        <span class="dashboard-shiprocket-balance__pill">
            <span class="dashboard-shiprocket-balance__brand">SR</span>
            @if($freshnessLabel)
                <span class="visually-hidden">{{ $freshnessLabel }}</span>
            @endif
            <span class="dashboard-shiprocket-balance__value">
                @if($shiprocketBalance->showsBalanceAmount())
                    ₹{{ number_format((float) $shiprocketBalance->balanceAmount, 2) }}
                @else
                    Unavailable
                @endif
            </span>
        </span>
    </div>
@endif