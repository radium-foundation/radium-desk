@php
    $missing = $row->productMissing;
    $details = $row->productDetails();
    $firstLine = $details[0] ?? null;
    $productTitle = is_array($firstLine)
        ? trim((string) ($firstLine['label'] ?? ''))
        : '';
    if ($productTitle === '') {
        $productTitle = preg_replace('/\s*·\s*\d+\s*Q.*$/', '', $row->productDisplay()) ?? $row->productDisplay();
    }
    $fullProductTitle = collect($details)
        ->map(static function (array $line): string {
            $label = trim((string) ($line['label'] ?? ''));
            $qty = $line['qty'] ?? null;

            return $qty !== null ? "{$label} (×{$qty})" : $label;
        })
        ->filter()
        ->implode(' · ');
    if ($fullProductTitle === '') {
        $fullProductTitle = $row->productDisplay();
    }
    $primaryQty = is_array($firstLine) ? ($firstLine['qty'] ?? null) : null;
    $extraLines = max(0, count($details) - 1);
@endphp

@if($missing)
    <div class="dashboard-hardware-product dashboard-hardware-product--missing">
        <span class="dashboard-hardware-product__line" title="{{ $fullProductTitle }}">
            <span class="dashboard-hardware-product__name">{{ $row->productDisplay() }}</span>
        </span>
        <div class="text-muted small">{{ $row->productExceptionAction() ?? 'View' }}</div>
    </div>
@elseif($row->productHasMore())
    <button type="button"
            class="dashboard-hardware-product dashboard-hardware-product--more"
            data-hardware-product-detail
            aria-expanded="false"
            aria-label="Show all products for {{ $row->sourceId }}">
        <span class="dashboard-hardware-product__line" title="{{ $fullProductTitle }}">
            <span class="dashboard-hardware-product__name">{{ $productTitle }}</span>
            @if($primaryQty !== null)
                <span class="dashboard-hardware-product-qty" aria-hidden="true">×{{ $primaryQty }}</span>
            @endif
            @if($extraLines > 0)
                <span class="dashboard-hardware-product-more">+{{ $extraLines }}</span>
            @endif
        </span>
    </button>
    <div class="dashboard-hardware-product-popover" hidden>
        <p class="dashboard-hardware-product-popover__title">Products</p>
        <ul class="dashboard-hardware-product-popover__list">
            @foreach($details as $line)
                <li>
                    {{ $line['label'] }}
                    @if($line['qty'] !== null)
                        — Qty {{ $line['qty'] }}
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@else
    <span class="dashboard-hardware-product" title="{{ $fullProductTitle }}">
        <span class="dashboard-hardware-product__line">
            <span class="dashboard-hardware-product__name">{{ $productTitle }}</span>
            @if($primaryQty !== null)
                <span class="dashboard-hardware-product-qty" aria-hidden="true">×{{ $primaryQty }}</span>
            @endif
        </span>
    </span>
@endif