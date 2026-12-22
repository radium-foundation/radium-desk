@php
    $history = $customerOrderHistory ?? null;
@endphp

@if(is_array($history) && ($history['resolved'] ?? false) && ($history['orders'] ?? []) !== [])
    <section class="c360-stitch-card" data-c360-stitch-card="order-history" data-customer-360-section="order-history">
        <h3 class="c360-stitch-card-title">Order history</h3>
        <p class="small text-muted mb-2">Retail POS and service orders for this customer identity (newest first).</p>
        <div data-c360-order-history-panel>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Date</th>
                            <th>Items</th>
                            <th>Serial</th>
                            <th>Payment</th>
                            <th>Shipping</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($history['orders'] as $row)
                            <tr class="{{ ! empty($row['is_highlighted']) ? 'table-primary' : '' }}">
                                <td>
                                    @if(($row['kind'] ?? null) === 'pos')
                                        <span class="badge text-bg-secondary me-1">POS</span>
                                        <a href="{{ $row['pos_sale_url'] ?? '#' }}" class="fw-semibold">{{ $row['order_id'] }}</a>
                                    @else
                                        <span class="fw-semibold">{{ $row['order_id'] }}</span>
                                    @endif
                                </td>
                                <td class="small">
                                    @php
                                        $rawOrderDate = $row['order_date'] ?? null;
                                        $orderDateForDisplay = $rawOrderDate instanceof \Carbon\CarbonInterface
                                            ? $rawOrderDate
                                            : (filled($rawOrderDate) ? \Illuminate\Support\Carbon::parse($rawOrderDate) : null);
                                    @endphp
                                    {{ $orderDateForDisplay !== null ? \App\Support\AppDateFormatter::date($orderDateForDisplay) : '—' }}
                                </td>
                                <td class="small">{{ $row['product_service'] ?? '—' }}</td>
                                <td class="small font-monospace">{{ $row['serial_number'] ?? '—' }}</td>
                                <td class="small">
                                    @if(($row['kind'] ?? null) === 'pos')
                                        {{ $row['payment_summary'] ?? '—' }}
                                        @if(! empty($row['wallet_amount']))
                                            <span class="badge text-bg-info ms-1">Radium Money</span>
                                        @endif
                                    @else
                                        {{ $row['spoke_label'] ?? $row['spoke'] ?? '—' }}
                                    @endif
                                </td>
                                <td class="small">
                                    @if(($row['kind'] ?? null) === 'pos')
                                        {{ $row['shipping_status'] ?? '—' }}
                                        @if(filled($row['statutory_invoice_number'] ?? null))
                                            · <a href="{{ $row['statutory_invoice_url'] ?? '#' }}">Invoice</a>
                                        @endif
                                    @else
                                        {{ $row['validity_label'] ?? '—' }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>
@endif