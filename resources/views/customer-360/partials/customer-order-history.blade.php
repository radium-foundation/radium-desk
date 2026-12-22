@php
    $history = $customerOrderHistory ?? null;
@endphp

@if(is_array($history) && ($history['resolved'] ?? false) && ($history['orders'] ?? []) !== [])
    <section class="c360-stitch-card" data-c360-stitch-card="order-history" data-customer-360-section="order-history">
        <h3 class="c360-stitch-card-title">Order history</h3>
        <p class="c360-order-history-intro">Retail POS and service orders for this customer (newest first).</p>
        <div class="c360-order-history-list" data-c360-order-history-panel>
            @foreach($history['orders'] as $row)
                @php
                    $isPos = ($row['kind'] ?? null) === 'pos';
                    $rawOrderDate = $row['order_date'] ?? null;
                    $orderDateForDisplay = $rawOrderDate instanceof \Carbon\CarbonInterface
                        ? $rawOrderDate
                        : (filled($rawOrderDate) ? \Illuminate\Support\Carbon::parse($rawOrderDate) : null);
                    $channelPill = $row['channel_pill'] ?? ($isPos ? 'POS' : 'RD Service');
                    $isCurrent = ! empty($row['is_highlighted']);
                    $showsShipping = (bool) ($row['shows_shipping'] ?? $isPos);
                    $serial = $row['serial_number'] ?? null;
                    $itemLine = trim(($row['product_service'] ?? '—').(filled($serial) ? ' · '.$serial : ''));
                @endphp
                <article class="c360-order-history-row{{ $isCurrent ? ' is-current' : '' }}"
                         data-c360-order-history-row
                         @if($isCurrent) data-c360-order-history-current @endif>
                    <div class="c360-order-history-line1">
                        <div class="c360-order-history-line1-main">
                            @if($isPos && filled($row['pos_sale_url'] ?? null))
                                <a href="{{ $row['pos_sale_url'] }}"
                                   class="c360-order-history-order-id">{{ $row['order_id'] }}</a>
                            @else
                                <span class="c360-order-history-order-id">{{ $row['order_id'] }}</span>
                            @endif
                            <span class="c360-order-history-pill">{{ $channelPill }}</span>
                            @if($isCurrent)
                                <span class="c360-order-history-pill c360-order-history-pill--current">Current</span>
                            @endif
                        </div>
                        <time class="c360-order-history-date" datetime="{{ $rawOrderDate ?? '' }}">
                            {{ $orderDateForDisplay !== null ? \App\Support\AppDateFormatter::date($orderDateForDisplay) : '—' }}
                        </time>
                    </div>
                    <div class="c360-order-history-line2">
                        <span class="c360-order-history-detail">{{ $itemLine }}</span>
                        <span class="c360-order-history-meta">
                            @if($isPos)
                                @if(filled($row['payment_summary'] ?? null) && ($row['payment_summary'] ?? '—') !== '—')
                                    <span>{{ $row['payment_summary'] }}</span>
                                @elseif(isset($row['total_amount']) && (float) $row['total_amount'] > 0)
                                    <span>₹{{ number_format((float) $row['total_amount'], 2) }}</span>
                                @endif
                                @if(! empty($row['wallet_amount']))
                                    <span class="c360-order-history-pill c360-order-history-pill--wallet">Radium Money</span>
                                @endif
                                @if(filled($row['statutory_invoice_number'] ?? null) && filled($row['statutory_invoice_url'] ?? null))
                                    <a href="{{ $row['statutory_invoice_url'] }}" class="c360-order-history-invoice-link">Invoice PDF</a>
                                @endif
                                @if($showsShipping && filled($row['shipping_status'] ?? null))
                                    <span class="c360-order-history-pill c360-order-history-pill--shipping">{{ $row['shipping_status'] }}</span>
                                @endif
                            @else
                                @if(filled($row['payment_summary'] ?? null))
                                    <span>{{ $row['payment_summary'] }}</span>
                                @endif
                                <span class="c360-order-history-pill c360-order-history-pill--service">{{ $row['service_status_badge'] ?? 'Pending' }}</span>
                            @endif
                        </span>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
@endif