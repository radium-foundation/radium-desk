@props([
    'healthCard' => [],
    'activeServices' => [],
    'summary' => [],
])

@php
    use App\Support\AppDateFormatter;

    $warrantyRaw = collect($activeServices)->firstWhere('label', 'Warranty')['status'] ?? ($healthCard['warranty_status'] ?? null);
    $amcRaw = collect($activeServices)->firstWhere('label', 'AMC')['status'] ?? null;
    $lastPayment = $healthCard['last_payment'] ?? null;
    $lastWhatsapp = $healthCard['last_whatsapp'] ?? [];
    $lastEmail = $healthCard['last_email'] ?? [];
    $lastCall = is_array($healthCard['last_call'] ?? null) ? $healthCard['last_call'] : null;
    $phone = trim((string) ($healthCard['phone'] ?? ''));
    $email = trim((string) ($healthCard['email'] ?? ''));
    $activeCases = (int) ($healthCard['active_service_cases'] ?? $summary['open_cases'] ?? 0);

    $mapServiceStatus = static function (?string $raw, string $type): array {
        if (! filled($raw) || $raw === 'Not Available') {
            return [
                'label' => $type === 'warranty' ? 'No Warranty Found' : 'No AMC',
                'variant' => 'neutral',
            ];
        }

        $lower = strtolower($raw);

        if (str_contains($lower, 'active')) {
            return ['label' => 'Active', 'variant' => 'success'];
        }

        if (str_contains($lower, 'expired')) {
            return ['label' => 'Expired', 'variant' => 'danger'];
        }

        if (str_contains($lower, 'not verified') || str_contains($lower, 'unverified')) {
            return ['label' => 'Not Verified', 'variant' => 'warning'];
        }

        if (str_contains($lower, 'verification pending') || (str_contains($lower, 'pending') && str_contains($lower, 'verif'))) {
            return ['label' => 'Verification Pending', 'variant' => 'warning'];
        }

        if ($type === 'amc' && (str_contains($lower, 'not enrolled') || str_contains($lower, 'no amc'))) {
            return ['label' => 'No AMC', 'variant' => 'neutral'];
        }

        if ($type === 'warranty' && str_contains($lower, 'no warranty')) {
            return ['label' => 'No Warranty Found', 'variant' => 'neutral'];
        }

        return ['label' => $raw, 'variant' => 'info'];
    };

    $mapCommStatus = static function (array $communication): array {
        $status = $communication['status'] ?? 'not_sent';

        return match ($status) {
            'sent' => ['label' => 'Sent', 'variant' => 'success'],
            'failed' => ['label' => 'Failed', 'variant' => 'danger'],
            default => ['label' => 'Never sent', 'variant' => 'neutral'],
        };
    };

    $warranty = $mapServiceStatus($warrantyRaw, 'warranty');
    $amc = $mapServiceStatus($amcRaw, 'amc');
    $whatsappComm = $mapCommStatus($lastWhatsapp);
    $emailComm = $mapCommStatus($lastEmail);

    $paymentAmount = null;
    $paymentMethod = null;

    if (is_array($lastPayment) && filled($lastPayment['label'] ?? null)) {
        $paymentParts = array_map('trim', explode('·', (string) $lastPayment['label'], 2));
        $paymentAmount = $paymentParts[0] ?? null;
        $paymentMethod = $paymentParts[1] ?? null;
    }
@endphp

<section {{ $attributes->merge(['class' => 'c360-customer-snapshot']) }}
         data-customer-360-section="health-card"
         aria-labelledby="c360-customer-snapshot-heading">
    <h2 class="c360-customer-snapshot-heading" id="c360-customer-snapshot-heading">Customer snapshot</h2>

    <div class="c360-snapshot-body">
        <div class="c360-snapshot-section">
            <div class="c360-snapshot-comm-list">
                <div class="c360-snapshot-comm-row c360-snapshot-comm-row--static" aria-label="Last call summary">
                    <span class="c360-snapshot-comm-main">
                        <span class="c360-snapshot-comm-channel">
                            <i class="bi bi-telephone c360-snapshot-comm-icon" aria-hidden="true"></i>
                            Last Call
                        </span>
                        @if($lastCall !== null)
                            <span class="c360-snapshot-status-chip c360-snapshot-status-chip--info">
                                {{ $lastCall['status_label'] ?? 'Unknown' }}
                            </span>
                            @if(filled($lastCall['occurred_at_label'] ?? null))
                                <time class="c360-snapshot-comm-time"
                                      @if(isset($lastCall['occurred_at']))
                                          datetime="{{ $lastCall['occurred_at']->toIso8601String() }}"
                                          title="{{ AppDateFormatter::timelineDatetime($lastCall['occurred_at']) }}"
                                      @endif>
                                    {{ $lastCall['occurred_at_label'] }}
                                </time>
                            @endif
                        @else
                            <span class="c360-snapshot-status-chip c360-snapshot-status-chip--neutral">No calls yet</span>
                        @endif
                    </span>
                </div>
            </div>
        </div>
    </div>
</section>
