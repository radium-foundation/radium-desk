@php
    $missing = $row->productMissing;
    $details = $row->productDetails();
    $firstLine = $details[0] ?? null;
    $productTitle = is_array($firstLine)
        ? trim((string) ($firstLine['short_label'] ?? $firstLine['label'] ?? ''))
        : '';
    if ($productTitle === '') {
        $productTitle = preg_replace('/\s*·\s*\d+\s*Q.*$/', '', $row->productDisplay()) ?? $row->productDisplay();
    }
    $primarySku = is_array($firstLine)
        ? trim((string) ($firstLine['sku'] ?? ''))
        : '';
    if ($primarySku === '') {
        $primarySku = trim((string) $row->sku);
    }
    $skuTitle = is_array($firstLine)
        ? trim((string) ($firstLine['sku_title'] ?? ''))
        : '';
    if ($skuTitle === '' && $primarySku !== '' && $primarySku !== '—') {
        $skuTitle = 'SKU '.$primarySku;
    }
    $fullProductTitle = collect($details)
        ->map(static function (array $line): string {
            $label = trim((string) ($line['label'] ?? ''));
            $short = trim((string) ($line['short_label'] ?? $label));
            $sku = trim((string) ($line['sku'] ?? ''));
            $qty = $line['qty'] ?? null;
            $segments = [$label !== '' ? $label : $short];
            if ($sku !== '') {
                $segments[] = 'SKU '.$sku;
            }

            $head = implode(' — ', array_filter($segments));
            if ($qty !== null) {
                return "{$head} (×{$qty})";
            }

            return $head;
        })
        ->filter()
        ->implode(' · ');
    if ($fullProductTitle === '') {
        $fullProductTitle = $row->productDisplay();
        if ($primarySku !== '') {
            $fullProductTitle .= ' — SKU '.$primarySku;
        }
    }
    $primaryQty = is_array($firstLine) ? ($firstLine['qty'] ?? null) : null;
    $extraLines = max(0, count($details) - 1);
@endphp

@if($missing)
    <span class="dashboard-hardware-product dashboard-hardware-product--missing"
          title="{{ $fullProductTitle }}">
        <span class="dashboard-hardware-product__line">
            <span class="dashboard-hardware-product__name">{{ $row->productDisplay() }}</span>
        </span>
    </span>
@elseif($row->productHasMore())
    <button type="button"
            class="dashboard-hardware-product dashboard-hardware-product--more"
            data-hardware-product-detail
            aria-expanded="false"
            aria-label="Products for {{ $row->sourceId }}: {{ $fullProductTitle }}">
        <span class="dashboard-hardware-product__line" title="{{ $fullProductTitle }}">
            <span class="dashboard-hardware-product__name">{{ $productTitle }}</span>
            @if($primarySku !== '' && $primarySku !== '—')
                <span class="dashboard-hardware-product-sku" title="{{ $skuTitle }}">{{ $primarySku }}</span>
            @endif
            @if($primaryQty !== null)
                <span class="dashboard-hardware-product-qty" aria-hidden="true">×{{ $primaryQty }}</span>
            @endif
            @if($extraLines > 0)
                <span class="dashboard-hardware-product-more">+{{ $extraLines }} more</span>
            @endif
        </span>
    </button>
    <div class="dashboard-hardware-product-popover" hidden>
        <p class="dashboard-hardware-product-popover__title">Products</p>
        <ul class="dashboard-hardware-product-popover__list">
            @foreach($details as $line)
                <li>
                    {{ $line['label'] }}
                    @if(filled($line['sku'] ?? null))
                        — {{ $line['sku'] }}
                    @endif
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
            @if($primarySku !== '' && $primarySku !== '—')
                <span class="dashboard-hardware-product-sku" title="{{ $skuTitle }}">{{ $primarySku }}</span>
            @endif
            @if($primaryQty !== null)
                <span class="dashboard-hardware-product-qty" aria-hidden="true">×{{ $primaryQty }}</span>
            @endif
        </span>
    </span>
@endif