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
        $statusTone = match ($packageNormalized) {
            'delivered' => 'delivered',
            'in_transit', 'out_for_delivery' => 'transit',
            default => match ($packageStatus) {
                'Delivered' => 'delivered',
                'In Transit', 'Out for Delivery' => 'transit',
                default => 'neutral',
            },
        };
        $timelineLabels = [
            'ordered' => 'Ordered',
            'serial' => 'Serial Assigned',
            'shipped' => 'Shipped',
            'out_for_delivery' => 'Out for Delivery',
            'delivered' => 'Delivered',
        ];
        $timelineTotal = count($journeySteps);
        $timelineCurrent = 0;
        $timelineCompleted = 0;
        foreach ($journeySteps as $index => $step) {
            $stepState = (string) ($step['state'] ?? '');
            if ($stepState === 'completed') {
                $timelineCompleted++;
            }
            if ($stepState === 'current') {
                $timelineCurrent = $index + 1;
            }
        }
        $timelinePosition = $timelineCurrent > 0 ? $timelineCurrent : $timelineCompleted;
        $isDelivered = $packageNormalized === \App\Enums\ShiprocketTrackNormalized::Delivered->value
            || strcasecmp($packageStatus, \App\Enums\ShiprocketTrackNormalized::Delivered->dashboardStatusLabel()) === 0;
        $deliveredHasDocuments = ($hardwareFulfilment['canDownloadDocuments'] ?? false)
            && $ready
            && $row->fulfilmentId
            && (($ready->labelUrl ?? null) || ($ready->manifestUrl ?? null));
        $showDeliveredOverflow = $isDelivered && (
            filled($hardwareFulfilment['showUrl'] ?? null)
            || $deliveredHasDocuments
            || filled($package['tracking_url'] ?? null)
        );
        $cancelledPreShipment = (bool) ($hardwareFulfilment['cancelledPreShipment'] ?? false);
    @endphp
    <section id="hardware-fulfilment"
             class="c360-section-card mb-3"
             data-customer-360-section="hardware-fulfilment"
             data-hardware-next-action="{{ $row->nextAction }}">
        <h2 class="h6 mb-2">Hardware &amp; Tracking</h2>
        <div class="c360-shipment-head">
            <div class="c360-shipment-head__main">
                <div class="c360-shipment-order">{{ $row->sourceId }}</div>
                @if($row->customer !== '—')
                    <div class="c360-shipment-customer">{{ $row->customer }}</div>
                @endif
                @if($row->productMissing)
                    <div class="c360-shipment-product text-danger">{{ $row->productDisplay() }}</div>
                @elseif($details !== [])
                    <div class="c360-shipment-product">
                        {{ collect($details)->map(function (array $line): string {
                            $text = $line['label'];
                            if ($line['qty'] !== null) {
                                $text .= ' · Qty '.$line['qty'];
                            }

                            return $text;
                        })->implode(', ') }}
                    </div>
                @else
                    <div class="c360-shipment-product">{{ $row->productDisplay() }}</div>
                @endif
                @if($row->serialDisplay() !== '—')
                    <div class="c360-shipment-serial">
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
            @if(($package['visible'] ?? false) === true)
                <span class="c360-shipment-status c360-shipment-status--{{ $statusTone }} c360-package-status">
                    @if($packageStatusIcon)
                        <i class="bi {{ $packageStatusIcon }}" aria-hidden="true"></i>
                    @endif
                    {{ $packageStatus }}
                </span>
            @else
                <span class="dashboard-hardware-status">{{ $row->operatorStatus() }}</span>
            @endif
        </div>

        @if(($package['visible'] ?? false) === true)
            <div class="c360-shipment-meta">
                @if(filled($package['courier'] ?? null))
                    <div class="c360-shipment-meta__item">
                        <div class="c360-shipment-meta__label">Courier</div>
                        <div class="c360-shipment-meta__value">{{ $package['courier'] }}</div>
                    </div>
                @endif
                @if(filled($package['awb'] ?? null))
                    <div class="c360-shipment-meta__item">
                        <div class="c360-shipment-meta__label">AWB</div>
                        <div class="c360-shipment-meta__value">
                            @if(filled($package['tracking_url'] ?? null))
                                <a class="c360-shipment-awb"
                                   href="{{ $package['tracking_url'] }}"
                                   target="_blank"
                                   rel="noopener noreferrer">{{ $package['awb'] }}</a>
                            @else
                                <button type="button"
                                        class="c360-shipment-awb"
                                        data-c360-copy-text="{{ $package['awb'] }}">
                                    {{ $package['awb'] }}
                                </button>
                            @endif
                        </div>
                    </div>
                @endif
                @if($lastScanLabel !== '')
                    <div class="c360-shipment-meta__item c360-shipment-meta__item--wide">
                        <div class="c360-shipment-meta__label">Last scan</div>
                        <div class="c360-shipment-meta__value">
                            @if($journeySteps !== [])
                                <details class="c360-last-scan-steps" data-c360-shipment-journey>
                                    <summary class="c360-last-scan-toggle" data-c360-last-scan-toggle>
                                        <span>{{ $lastScanLabel }}</span>
                                        @if(filled($package['last_scan_at_display'] ?? null))
                                            <span class="c360-shipment-meta__aside">— {{ $package['last_scan_at_display'] }}</span>
                                        @endif
                                        <i class="bi bi-chevron-down c360-last-scan-chevron" aria-hidden="true"></i>
                                    </summary>
                                    <div class="c360-shipment-timeline">
                                        <div class="c360-shipment-timeline__head">
                                            <span>Shipment Timeline</span>
                                            <span class="c360-shipment-timeline__count">{{ $timelinePosition }} of {{ $timelineTotal }} stages</span>
                                        </div>
                                        <ol class="c360-shipment-timeline__rail">
                                            @foreach($journeySteps as $step)
                                                @php
                                                    $stepState = (string) ($step['state'] ?? 'upcoming');
                                                    $stepKey = (string) ($step['key'] ?? '');
                                                    $stepLabel = $timelineLabels[$stepKey] ?? (string) ($step['label'] ?? '');
                                                    $stepDetail = trim((string) ($step['detail'] ?? ''));
                                                @endphp
                                                <li class="c360-shipment-timeline__item c360-shipment-timeline__item--{{ $stepState }}"
                                                    data-c360-shipment-step="{{ $stepKey }}"
                                                    data-c360-shipment-state="{{ $stepState }}">
                                                    <span class="c360-shipment-timeline__dot" aria-hidden="true">
                                                        @if($stepState === 'completed')
                                                            <i class="bi bi-check"></i>
                                                        @endif
                                                    </span>
                                                    <span class="c360-shipment-timeline__body">
                                                        <span class="c360-shipment-timeline__label">{{ $stepLabel }}</span>
                                                        @if($stepState === 'current')
                                                            <span class="c360-shipment-timeline__pill">Current status</span>
                                                        @elseif($stepState === 'upcoming')
                                                            <span class="c360-shipment-timeline__pending">Pending</span>
                                                        @endif
                                                        @if($stepDetail !== '' && $stepDetail !== 'Pending')
                                                            <span class="c360-shipment-timeline__detail" title="{{ $stepDetail }}">
                                                                {{ $stepDetail }}
                                                                @if($stepKey === 'shipped' && filled($step['tracking_url'] ?? null))
                                                                    <a class="c360-shipment-timeline__track"
                                                                       href="{{ $step['tracking_url'] }}"
                                                                       target="_blank"
                                                                       rel="noopener noreferrer">Track</a>
                                                                @endif
                                                            </span>
                                                        @endif
                                                    </span>
                                                </li>
                                            @endforeach
                                        </ol>
                                    </div>
                                </details>
                            @else
                                <span>{{ $lastScanLabel }}</span>
                                @if(filled($package['last_scan_at_display'] ?? null))
                                    <span class="c360-shipment-meta__aside">— {{ $package['last_scan_at_display'] }}</span>
                                @endif
                            @endif
                        </div>
                    </div>
                @endif
                @if(filled($package['edd_display'] ?? null))
                    <div class="c360-shipment-meta__item">
                        <div class="c360-shipment-meta__label">EDD</div>
                        <div class="c360-shipment-meta__value">{{ $package['edd_display'] }}</div>
                    </div>
                @endif
                @if(filled($package['last_synced_display'] ?? null))
                    <div class="c360-shipment-meta__item">
                        <div class="c360-shipment-meta__label">Last synced</div>
                        <div class="c360-shipment-meta__value">{{ $package['last_synced_display'] }}</div>
                    </div>
                @endif
                @if($package['stale'] ?? false)
                    <div class="c360-shipment-meta__item">
                        <div class="c360-shipment-meta__label">Sync</div>
                        <div class="c360-shipment-meta__value">Stale</div>
                    </div>
                @elseif($package['never_synced'] ?? false)
                    <div class="c360-shipment-meta__item">
                        <div class="c360-shipment-meta__label">Sync</div>
                        <div class="c360-shipment-meta__value">Never synced</div>
                    </div>
                @endif
            </div>
            @unless($isDelivered)
            <div class="c360-shipment-tools c360-live-package-actions d-flex align-items-center justify-content-start gap-2" role="group" aria-label="Live package status actions">
                    @if($trackingRefreshUrl)
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary c360-shipment-tool"
                                aria-label="Refresh tracking"
                                title="Refresh tracking"
                                data-c360-hardware-tracking-refresh="{{ $trackingRefreshUrl }}">
                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                        </button>
                    @endif
                    @if(filled($package['copy_summary'] ?? null))
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary c360-shipment-tool"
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
                                class="btn btn-sm btn-outline-secondary c360-shipment-tool"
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
                                class="btn btn-sm btn-outline-secondary c360-shipment-tool"
                                aria-label="WhatsApp tracking update"
                                title="WhatsApp tracking update"
                                data-c360-hardware-tracking-share="{{ $package['whatsapp_post_url'] }}"
                                data-c360-hardware-tracking-channel="whatsapp"
                                data-c360-hardware-tracking-phone-masked="{{ $package['masked_phone'] ?? '' }}">
                            <i class="bi bi-whatsapp" aria-hidden="true"></i>
                        </button>
                    @elseif($package['can_whatsapp'] ?? false)
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary c360-shipment-tool"
                                aria-label="WhatsApp tracking update"
                                title="WhatsApp tracking update"
                                data-c360-hardware-tracking-whatsapp="{{ $package['whatsapp_url'] }}">
                            <i class="bi bi-whatsapp" aria-hidden="true"></i>
                        </button>
                    @endif
                    @if(filled($package['tracking_url'] ?? null))
                        <a class="btn btn-sm btn-outline-secondary c360-shipment-tool"
                           href="{{ $package['tracking_url'] }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           aria-label="Track package"
                           title="Track package">
                            <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                        </a>
                    @endif
                </div>
            @endunless
        @endif

        @if($isRin)
            <p class="small mb-1 mt-3">Hardware cannot start yet.</p>
            <p class="small text-muted mb-2">Verified RIN → Desk hardware mapping is required.</p>
        @elseif($cancelledPreShipment)
            <p class="small text-muted mb-2 mt-3">Cancelled before pickup — ready for refund / Radium Money</p>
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
            @if(! $cancelledPreShipment && $showPrimary && $actionDialogUrl)
                <button type="button"
                        class="btn btn-sm btn-primary"
                        data-hardware-action-dialog="{{ $actionDialogUrl }}">
                    {{ $row->nextAction }}
                </button>
            @elseif($isRin)
                <span class="btn btn-sm btn-outline-primary">View</span>
            @endif
            @unless($isDelivered)
                @if($hardwareFulfilment['showUrl'] ?? null)
                    <a class="btn btn-sm btn-outline-secondary c360-compact-action c360-shipment-action" href="{{ $hardwareFulfilment['showUrl'] }}" title="Open Fulfilment" aria-label="Open Fulfilment">Fulfilment</a>
                @endif
                @if(! $cancelledPreShipment && ($hardwareFulfilment['canDownloadDocuments'] ?? false) && $ready && $row->fulfilmentId)
                    @include('inventory.hardware-fulfilments.fragments.document-downloads', [
                        'fulfilment' => $row->fulfilmentId,
                        'ready' => $ready,
                        'wrapperClass' => 'mb-0',
                        'compactLabels' => true,
                        'linkClass' => 'c360-shipment-action',
                        'labelId' => 'c360-hardware-label-download',
                        'manifestId' => 'c360-hardware-manifest-download',
                    ])
                @endif
            @endunless
            @if($showDeliveredOverflow)
                <div class="dropdown c360-shipment-overflow" data-c360-shipment-overflow>
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary"
                            data-bs-toggle="dropdown"
                            aria-expanded="false"
                            aria-label="More shipment actions">⋯</button>
                    <div class="dropdown-menu dropdown-menu-end">
                        @if($hardwareFulfilment['showUrl'] ?? null)
                            <a class="dropdown-item" href="{{ $hardwareFulfilment['showUrl'] }}">Fulfilment</a>
                        @endif
                        @if($deliveredHasDocuments && ($ready->labelUrl ?? null))
                            <a class="dropdown-item"
                               href="{{ route('inventory.hardware-fulfilments.label.download', $row->fulfilmentId) }}"
                               id="c360-hardware-label-download">Label</a>
                        @endif
                        @if($deliveredHasDocuments && ($ready->manifestUrl ?? null))
                            <a class="dropdown-item"
                               href="{{ route('inventory.hardware-fulfilments.manifest.download', $row->fulfilmentId) }}"
                               id="c360-hardware-manifest-download">Manifest</a>
                        @endif
                        @if(filled($package['tracking_url'] ?? null))
                            <a class="dropdown-item"
                               href="{{ $package['tracking_url'] }}"
                               target="_blank"
                               rel="noopener noreferrer">Track package</a>
                        @endif
                    </div>
                </div>
            @endif
            @if($showSendReview)
                <div class="dropdown c360-send-review">
                    <button type="button"
                            class="btn btn-sm btn-outline-primary dropdown-toggle c360-compact-action c360-shipment-action c360-shipment-action--review"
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