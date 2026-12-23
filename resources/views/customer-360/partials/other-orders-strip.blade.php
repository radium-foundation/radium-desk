@php
    use App\Support\Customer360\Customer360OtherOrdersRowPresenter;

    $history = $customerOrderHistory ?? null;
    $otherOrders = [];
    if (is_array($history) && ($history['resolved'] ?? false)) {
        foreach ($history['orders'] ?? [] as $row) {
            if (! empty($row['is_highlighted'])) {
                continue;
            }
            $otherOrders[] = $row;
        }
    }
    $visibleLimit = 5;
    $totalOther = count($otherOrders);
    $initialRows = array_slice($otherOrders, 0, $visibleLimit);
    $hiddenRows = array_slice($otherOrders, $visibleLimit);
    $rowPresenter = app(Customer360OtherOrdersRowPresenter::class);
@endphp

@if($totalOther > 0)
    <div class="c360-other-orders"
         data-customer-360-section="other-orders"
         data-c360-other-orders-strip>
        <div class="c360-other-orders-head">
            <span class="c360-other-orders-title">Other orders</span>
            @if($totalOther > $visibleLimit)
                <button type="button"
                        class="btn btn-link btn-sm p-0 c360-other-orders-toggle"
                        data-c360-other-orders-toggle
                        data-total-count="{{ $totalOther }}"
                        aria-expanded="false">
                    Show all ({{ $totalOther }})
                </button>
            @endif
        </div>
        <ul class="c360-other-orders-list">
            @foreach([...$initialRows, ...$hiddenRows] as $index => $row)
                @php
                    $isPos = ($row['kind'] ?? null) === 'pos';
                    $presented = $rowPresenter->present($row);
                    $switchIncidentId = $row['drawer_incident_id'] ?? null;
                    $isHidden = $index >= $visibleLimit;
                @endphp
                <li @class(['c360-other-orders-row', 'd-none' => $isHidden])
                    @if($isHidden) data-c360-other-orders-collapsed @endif>
                    @if(filled($switchIncidentId))
                        <button type="button"
                                class="c360-other-orders-link"
                                data-c360-switch-incident
                                data-incident-id="{{ $switchIncidentId }}"
                                data-reference-label="{{ $row['order_id'] ?? '' }}">
                            @include('customer-360.partials.other-orders-strip-row', [
                                'presented' => $presented,
                                'row' => $row,
                            ])
                        </button>
                    @elseif($isPos && filled($row['pos_sale_url'] ?? null))
                        <a href="{{ $row['pos_sale_url'] }}" class="c360-other-orders-link" target="_blank" rel="noopener">
                            @include('customer-360.partials.other-orders-strip-row', [
                                'presented' => $presented,
                                'row' => $row,
                            ])
                        </a>
                    @else
                        <div class="c360-other-orders-link c360-other-orders-link--static">
                            @include('customer-360.partials.other-orders-strip-row', [
                                'presented' => $presented,
                                'row' => $row,
                            ])
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif