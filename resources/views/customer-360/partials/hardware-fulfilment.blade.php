@php
    $hardwareFulfilment = $hardwareFulfilment ?? null;
@endphp

@if(is_array($hardwareFulfilment) && isset($hardwareFulfilment['row']))
    @php
        $row = $hardwareFulfilment['row'];
        $ready = $hardwareFulfilment['ready'] ?? null;
        $package = is_array($hardwareFulfilment['package'] ?? null) ? $hardwareFulfilment['package'] : [];
        $isRin = $row->source === 'RIN' && ! $row->hasFulfilment;
        $canOperate = (bool) ($hardwareFulfilment['canOperate'] ?? false);
        $canAdminFulfilmentControls = (bool) ($hardwareFulfilment['canAdminFulfilmentControls'] ?? false);
        $showPrimary = $row->mutatingAction
            && $canAdminFulfilmentControls
            && (
                ($row->hasFulfilment && ($hardwareFulfilment['showUrl'] ?? null))
                || ($row->nextAction === 'Open Fulfilment' && $row->supportOrderId)
            );
        $actionDialogUrl = $row->hasFulfilment && $row->fulfilmentId
            ? route('inventory.hardware-fulfilments.action-dialog', $row->fulfilmentId)
            : $row->awaitingActionDialogUrl();
        $details = $row->productDetails();
        $trackingRefreshUrl = $hardwareFulfilment['trackingRefreshUrl'] ?? null;
        $reviewOrderCode = trim((string) $row->sourceId);
        $reviewOrderPrefix = strtoupper($reviewOrderCode);
        $showSendReview = $reviewOrderCode !== ''
            && (str_starts_with($reviewOrderPrefix, 'RBP') || str_starts_with($reviewOrderPrefix, 'RDE'));
        $journey = is_array($hardwareFulfilment['journey'] ?? null) ? $hardwareFulfilment['journey'] : [];
        $journeySteps = is_array($journey['steps'] ?? null) ? $journey['steps'] : [];
        $packageStatus = (string) ($package['status_label'] ?? 'Not tracked yet');
        $packageNormalized = (string) ($package['normalized'] ?? '');
        $packageStatusIcon = match ($packageNormalized) {
            'delivered' => 'bi-check-circle',
            'in_transit', 'out_for_delivery' => 'bi-truck',
            default => match ($packageStatus) {
                'Delivered' => 'bi-check-circle',
                'In Transit', 'Out for Delivery' => 'bi-truck',
                default => null,
            },
        };
        $lastScanLabel = trim((string) ($package['last_scan_activity'] ?? ''));
        if (filled($package['last_scan_location'] ?? null)) {
            $lastScanLabel .= ' · '.$package['last_scan_location'];
        }
    @endphp
    <section id="hardware-fulfilment"
             class="c360-section-card mb-3"
             data-customer-360-section="hardware-fulfilment"
             data-hardware-next-action="{{ $row->nextAction }}">
        <h2 class="h6 mb-2">Hardware &amp; Tracking</h2>
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
            <div>
                <div class="fw-semibold">{{ $row->sourceId }}</div>
                @if($row->customer !== '—')
                    <div class="text-muted small">{{ $row->customer }}</div>
                @endif
                @if($row->productMissing)
                    <div class="text-danger small">{{ $row->productDisplay() }}</div>
                @elseif($details !== [])
                    <div class="small">
                        {{ collect($details)->map(function (array $line): string {
                            $text = $line['label'];
                            if ($line['qty'] !== null) {
                                $text .= ' · Qty '.$line['qty'];
                            }

                            return $text;
                        })->implode(', ') }}
                    </div>
                @else
                    <div class="small">{{ $row->productDisplay() }}</div>
                @endif
                @if($row->serialDisplay() !== '—')
                    <div class="text-muted small">
                        Serial
                        @include('inventory.hardware-fulfilments.fragments.serial-summary', [
                            'serials' => $row->allocatedSerials(),
                            'expected' => $row->expectedSerialQuantity,
                            'compact' => $row->serialDisplay(),
                            'id' => 'c360-hardware-serial-summary-'.($row->fulfilmentId ?? $row->sourceId),
                            'wrapperClass' => 'd-inline-block',
                        ])
                    </div>
                @endif
            </div>
            @if(($package['visible'] ?? false) !== true)
                <span class="dashboard-hardware-status">{{ $row->operatorStatus() }}</span>
            @endif
        </div>

        @if(($package['visible'] ?? false) === true)
            <div class="border rounded p-3 mb-3 bg-light-subtle">
                <div class="h6 mb-2">Live Package Status</div>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span class="badge text-bg-secondary c360-package-status">
                        @if($packageStatusIcon)
                            <i class="bi {{ $packageStatusIcon }}" aria-hidden="true"></i>
                        @endif
                        {{ $packageStatus }}
                    </span>
                    @if($package['stale'] ?? false)
                        <span class="badge text-bg-warning-subtle border text-dark">Stale</span>
                    @elseif($package['never_synced'] ?? false)
                        <span class="badge text-bg-light border text-muted">Never synced</span>
                    @endif
                </div>
                <dl class="row small mb-2">
                    @if(filled($package['courier'] ?? null))
                        <dt class="col-4">Courier</dt>
                        <dd class="col-8 mb-1 d-flex align-items-center gap-2">
                            <span>{{ $package['courier'] }}</span>
                        </dd>
                    @endif
                    @if(filled($package['awb'] ?? null))
                        <dt class="col-4">AWB</dt>
                        <dd class="col-8 mb-1">
                            <button type="button"
                                    class="btn btn-link btn-sm p-0 align-baseline"
                                    data-c360-copy-text="{{ $package['awb'] }}">
                                {{ $package['awb'] }}
                            </button>
                        </dd>
                    @endif
                    @if($lastScanLabel !== '')
                        <dt class="col-4">Last scan</dt>
                        <dd class="col-8 mb-1">
                            @if($journeySteps !== [])
                                <details class="c360-last-scan-steps" data-c360-shipment-journey>
                                    <summary class="c360-last-scan-toggle" data-c360-last-scan-toggle>
                                        <span>{{ $lastScanLabel }}</span>
                                        @if(filled($package['last_scan_at_display'] ?? null))
                                            <span class="text-muted">— {{ $package['last_scan_at_display'] }}</span>
                                        @endif
                                        <i class="bi bi-chevron-down c360-last-scan-chevron" aria-hidden="true"></i>
                                    </summary>
                                    <ol class="c360-shipment-milestones">
                                        @foreach($journeySteps as $step)
                                            <li class="c360-shipment-milestones__step c360-shipment-milestones__step--{{ $step['state'] ?? 'upcoming' }}"
                                                data-c360-shipment-step="{{ $step['key'] ?? '' }}"
                                                data-c360-shipment-state="{{ $step['state'] ?? 'upcoming' }}">
                                                <span class="c360-shipment-milestones__label">{{ $step['label'] ?? '' }}</span>
                                                <span class="c360-shipment-milestones__detail" title="{{ $step['detail'] ?? '' }}">
                                                    {{ $step['detail'] ?? '' }}
                                                    @if(($step['key'] ?? '') === 'shipped' && filled($step['tracking_url'] ?? null))
                                                        <a class="c360-shipment-milestones__track"
                                                           href="{{ $step['tracking_url'] }}"
                                                           target="_blank"
                                                           rel="noopener noreferrer">Track</a>
                                                    @endif
                                                </span>
                                            </li>
                                        @endforeach
                                    </ol>
                                </details>
                            @else
                                <span>{{ $lastScanLabel }}</span>
                                @if(filled($package['last_scan_at_display'] ?? null))
                                    <span class="text-muted">— {{ $package['last_scan_at_display'] }}</span>
                                @endif
                            @endif
                        </dd>
                    @endif
                    @if(filled($package['edd_display'] ?? null))
                        <dt class="col-4">EDD</dt>
                        <dd class="col-8 mb-1">{{ $package['edd_display'] }}</dd>
                    @endif
                    @if(filled($package['last_synced_display'] ?? null))
                        <dt class="col-4">Last synced</dt>
                        <dd class="col-8 mb-1">{{ $package['last_synced_display'] }}</dd>
                    @endif
                </dl>
                <div class="c360-live-package-actions d-flex flex-wrap align-items-center justify-content-start gap-2 mb-2" role="group" aria-label="Live package status actions">
                    @if($trackingRefreshUrl)
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary"
                                aria-label="Refresh tracking"
                                title="Refresh tracking"
                                data-c360-hardware-tracking-refresh="{{ $trackingRefreshUrl }}">
                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                        </button>
                    @endif
                    @if(filled($package['copy_summary'] ?? null))
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary"
                                aria-label="Copy tracking update"
                                title="Copy tracking update"
                                data-c360-copy-tracking-update
                                data-c360-tracking-copy="{{ $package['copy_summary'] }}"
                                data-c360-tracking-courier="{{ $package['courier'] ?? '' }}"
                                data-c360-tracking-awb="{{ $package['awb'] ?? '' }}"
                                data-c360-tracking-status="{{ $package['status_label'] ?? '' }}">
                            <i class="bi bi-clipboard" aria-hidden="true"></i>
                        </button>
                    @endif
                    @if($package['can_email'] ?? false)
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary"
                                aria-label="Email tracking update"
                                title="Email tracking update"
                                data-c360-hardware-tracking-share="{{ $package['email_url'] }}"
                                data-c360-hardware-tracking-channel="email"
                                data-c360-hardware-tracking-email-masked="{{ $package['masked_email'] ?? '' }}">
                            <i class="bi bi-envelope" aria-hidden="true"></i>
                        </button>
                    @endif
                    @if(($package['whatsapp_mode'] ?? '') === 'template' && filled($package['whatsapp_post_url'] ?? null))
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary"
                                aria-label="WhatsApp tracking update"
                                title="WhatsApp tracking update"
                                data-c360-hardware-tracking-share="{{ $package['whatsapp_post_url'] }}"
                                data-c360-hardware-tracking-channel="whatsapp"
                                data-c360-hardware-tracking-phone-masked="{{ $package['masked_phone'] ?? '' }}">
                            <i class="bi bi-whatsapp" aria-hidden="true"></i>
                        </button>
                    @elseif($package['can_whatsapp'] ?? false)
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary"
                                aria-label="WhatsApp tracking update"
                                title="WhatsApp tracking update"
                                data-c360-hardware-tracking-whatsapp="{{ $package['whatsapp_url'] }}">
                            <i class="bi bi-whatsapp" aria-hidden="true"></i>
                        </button>
                    @endif
                    @if(filled($package['tracking_url'] ?? null))
                        <a class="btn btn-sm btn-outline-secondary"
                           href="{{ $package['tracking_url'] }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           aria-label="Track package"
                           title="Track package">
                            <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                        </a>
                    @endif
                </div>
            </div>
        @endif

        @if($isRin)
            <p class="small mb-1 mt-3">Hardware cannot start yet.</p>
            <p class="small text-muted mb-2">Verified RIN → Desk hardware mapping is required.</p>
        @elseif($hardwareFulfilment['currentCaption'] ?? null)
            <p class="small text-muted mb-2 mt-3">{{ $hardwareFulfilment['currentCaption'] }}</p>
        @endif
        @if(($hardwareFulfilment['canReceiveReturn'] ?? false) && ($row->fulfilmentId ?? null))
            @include('inventory.hardware-fulfilments.fragments.receive-return-serial', [
                'fulfilmentId' => $row->fulfilmentId,
                'serials' => $hardwareFulfilment['receiveReturnSerials'] ?? collect(),
                'compact' => true,
            ])
        @endif
        <div class="c360-fulfilment-actions d-flex flex-wrap gap-2 align-items-center justify-content-start">
            @if($showPrimary && $actionDialogUrl)
                <button type="button"
                        class="btn btn-sm btn-primary"
                        data-hardware-action-dialog="{{ $actionDialogUrl }}">
                    {{ $row->nextAction }}
                </button>
            @elseif($isRin)
                <span class="btn btn-sm btn-outline-primary">View</span>
            @endif
            @if($hardwareFulfilment['showUrl'] ?? null)
                <a class="btn btn-sm btn-outline-secondary c360-compact-action" href="{{ $hardwareFulfilment['showUrl'] }}" title="Open Fulfilment" aria-label="Open Fulfilment">Fulfilment</a>
            @endif
            @if(($hardwareFulfilment['canDownloadDocuments'] ?? false) && $ready && $row->fulfilmentId)
                @include('inventory.hardware-fulfilments.fragments.document-downloads', [
                    'fulfilment' => $row->fulfilmentId,
                    'ready' => $ready,
                    'wrapperClass' => 'mb-0',
                    'compactLabels' => true,
                    'labelId' => 'c360-hardware-label-download',
                    'manifestId' => 'c360-hardware-manifest-download',
                ])
            @endif
            @if($showSendReview)
                <div class="dropdown c360-send-review">
                    <button type="button"
                            class="btn btn-sm btn-outline-primary dropdown-toggle c360-compact-action"
                            data-c360-send-review
                            data-bs-toggle="dropdown"
                            data-bs-auto-close="outside"
                            data-review-links-url="{{ route('customer-360.orders.review-links', ['orderCode' => $reviewOrderCode]) }}"
                            data-review-request-url="{{ route('customer-360.orders.review-requests', ['orderCode' => $reviewOrderCode]) }}"
                            title="Send Review"
                            aria-label="Send Review"
                            aria-expanded="false">Review</button>
                    <div class="dropdown-menu dropdown-menu-end p-3 c360-send-review__menu" data-c360-send-review-panel>
                        <p class="small text-muted mb-0">Loading review links…</p>
                    </div>
                </div>
            @endif
        </div>
    </section>
@endif