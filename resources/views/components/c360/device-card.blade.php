@props([
    'device' => [],
    'activeServices' => [],
    'order' => null,
    'compact' => false,
])

@php
    use App\Support\Customer360\Customer360ServicePlanLabelPresenter;

    $hasSerial = filled($device['serial_number'] ?? null);
    $syncStatus = $device['serial_sync_status'] ?? \App\Enums\RadiumBoxEnrichmentSyncStatus::NotSynced->value;
    $isPending = ! $hasSerial && $syncStatus === \App\Enums\RadiumBoxEnrichmentSyncStatus::Pending->value;
    $isFailed = ! $hasSerial && $syncStatus === \App\Enums\RadiumBoxEnrichmentSyncStatus::Failed->value;
    $canManualSync = (bool) ($device['can_manual_sync'] ?? false);
    $showDiagnostics = (bool) ($device['show_sync_diagnostics'] ?? false);
    $servicePlanRaw = $device['service_plan']
        ?? collect($activeServices)->firstWhere('label', 'Service Plan')['status']
        ?? null;
    $servicePlan = Customer360ServicePlanLabelPresenter::compactForAgent(
        is_scalar($servicePlanRaw) ? (string) $servicePlanRaw : null,
    );
    $modelShort = $device['model_short'] ?? null;
    $modelCanonical = $device['model_canonical'] ?? ($device['product_name'] ?? null);
    $syncLabel = match (true) {
        $isPending => 'Syncing',
        $isFailed => 'Sync failed',
        $hasSerial => 'Synced',
        default => $device['sync_status_label'] ?? 'Not synced',
    };
    $syncVariant = match (true) {
        $isPending => 'waiting',
        $isFailed => 'danger',
        $hasSerial => 'success',
        default => 'neutral',
    };
@endphp

<section {{ $attributes->merge(['class' => 'c360-device-card'.($compact ? ' c360-device-card--compact' : '')]) }}
         data-customer-360-section="device"
         aria-labelledby="c360-device-card-heading">
    @unless($compact)
        <div class="c360-device-card-header">
            <div class="c360-device-card-icon" aria-hidden="true">
                <i class="bi bi-hdd-stack"></i>
            </div>
            <div class="c360-device-card-title-wrap">
                <h3 class="c360-device-card-heading" id="c360-device-card-heading">Current device</h3>
            </div>
        </div>
    @else
        <h3 class="visually-hidden" id="c360-device-card-heading">Current device</h3>
    @endunless

    @php
        $rdService = collect($activeServices)->firstWhere('label', 'RD Service');
        $warrantyStatus = collect($activeServices)->firstWhere('label', 'Warranty')['status'] ?? 'Not Available';
        $amcStatus = collect($activeServices)->firstWhere('label', 'AMC')['status'] ?? 'Not Available';
    @endphp
    <div class="c360-product-heading">
        <div class="c360-product-heading-title">
            <p class="c360-device-card-model mb-0">
                @if(filled($modelShort))
                    {{ $modelShort }}
                @elseif(filled($modelCanonical))
                    {{ $modelCanonical }}
                @else
                    <x-c360.unavailable-pill />
                @endif
            </p>
            @if(filled($modelCanonical) && $modelCanonical !== $modelShort && filled($modelShort))
                <p class="c360-device-card-model-canonical mb-0">{{ $modelCanonical }}</p>
            @endif
        </div>
        @unless($compact)
            <div class="c360-product-order">
                <span>{{ ($device['is_inquiry'] ?? false) ? 'Case:' : 'Order:' }}</span>
                @if($device['is_inquiry'] ?? false)
                    @if(filled($device['case_reference'] ?? null))
                        <x-customer-360-inline-copy
                            :value="$device['case_reference']"
                            label="Case"
                            copy-key="case-reference"
                        />
                    @else
                        <x-c360.unavailable-pill />
                    @endif
                @elseif($order !== null && ! $order->isInquiryOrder())
                    <x-order-identifier
                        :order="$order"
                        :href="route('orders.show', $order)"
                        class="font-monospace"
                    />
                @elseif(filled($device['order_id'] ?? null))
                    <x-customer-360-inline-copy
                        :value="$device['order_id']"
                        label="Order ID"
                        copy-key="order-id"
                    />
                @else
                    <x-c360.unavailable-pill />
                @endif
            </div>
        @endunless
    </div>

    <div class="c360-v2-kv-grid c360-product-facts" data-customer-360-section="active-services">
        <div class="c360-v2-kv">
            <span class="c360-snapshot-field-label">Serial</span>
            <span class="c360-product-serial">
                @if($hasSerial)
                    <x-customer-360-inline-copy
                        :value="$device['serial_number']"
                        label="Serial Number"
                        copy-key="serial"
                    />
                @else
                    <x-c360.unavailable-pill />
                @endif
                @if($canManualSync)
                    <button type="button"
                            class="c360-device-card-sync-btn"
                            data-customer-360-radiumbox-sync
                            data-sync-url="{{ $device['manual_sync_url'] }}"
                            title="Retry RadiumBox synchronization"
                            aria-label="Retry RadiumBox synchronization">
                        <x-heroicon.arrow-path />
                    </button>
                @endif
            </span>
        </div>
        <div class="c360-v2-kv">
            <span class="c360-snapshot-field-label">RD Service</span>
            <span>{{ $rdService['status'] ?? 'Not Available' }}</span>
        </div>
        <div class="c360-v2-kv">
            <span class="c360-device-card-row-label">Service Plan</span>
            <span title="{{ is_scalar($servicePlanRaw) ? (string) $servicePlanRaw : '' }}">{{ $servicePlan ?: '—' }}</span>
        </div>
        <div class="c360-v2-kv">
            <span class="c360-snapshot-field-label">Warranty</span>
            <span>{{ $warrantyStatus === 'Not Available' ? 'No' : $warrantyStatus }}</span>
        </div>
        <div class="c360-v2-kv">
            <span class="c360-snapshot-field-label">AMC</span>
            <span>{{ $amcStatus === 'Not Available' ? 'No' : $amcStatus }}</span>
        </div>
        @if($device['is_inquiry'] ?? false)
            <div class="c360-v2-kv">
                <span class="c360-snapshot-field-label">Type</span>
                <span>Enquiry</span>
            </div>
        @endif
    </div>

    <div class="c360-device-card-status-chips c360-product-sync">
        <x-c360.chip
            :value="$syncLabel"
            :variant="$syncVariant"
            :icon="$hasSerial ? 'bi-check-circle' : null"
            class="c360-chip--compact"
        />
        @if($hasSerial && ($device['show_sync_freshness'] ?? false))
            <x-c360.chip
                :value="$device['last_synced_relative'] ?? $device['last_synced_label'] ?? 'Synced'"
                variant="neutral"
                icon="bi-clock"
                class="c360-chip--compact"
            />
        @endif
        @if(! $compact && filled($device['service_reference'] ?? null))
            <x-c360.chip :value="$device['service_reference']" variant="info" class="c360-chip--compact" />
        @endif
        @if($device['is_inquiry'] ?? false)
            <x-c360.chip value="Enquiry" variant="neutral" class="c360-chip--compact" />
        @endif
    </div>

    @if($showDiagnostics)
        <details class="c360-device-card-diagnostics" data-customer-360-sync-diagnostics>
            <summary class="c360-device-card-diagnostics-summary">Sync diagnostics</summary>
            <dl class="c360-device-card-diagnostics-grid">
                <div>
                    <dt>Status</dt>
                    <dd>{{ $device['sync_status_label'] ?? 'Not synced' }}</dd>
                </div>
                @if(filled($device['last_attempt_at'] ?? null))
                    <div>
                        <dt>Last attempt</dt>
                        <dd>{{ $device['last_attempt_at'] }}</dd>
                    </div>
                @endif
                @if($isFailed && filled($device['last_sync_error'] ?? null))
                    <div>
                        <dt>Reason</dt>
                        <dd>{{ $device['last_sync_error'] }}</dd>
                    </div>
                @endif
            </dl>
        </details>
    @endif
</section>
