<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $sale->invoice_number }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #111; }
        h1 { font-size: 1.4rem; margin-bottom: 0.25rem; }
        table { width: 100%; border-collapse: collapse; margin-top: 1.5rem; }
        th, td { text-align: left; padding: 0.4rem 0.5rem; border-bottom: 1px solid #ddd; }
        .muted { color: #555; }
        .totals { margin-top: 1rem; max-width: 16rem; margin-left: auto; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
    <p class="no-print"><a href="{{ route('pos.sales.show', $sale) }}">Back to sale</a> · <button type="button" onclick="window.print()">Print</button></p>
    <h1>Internal receipt {{ $sale->invoice_number }}</h1>
    <p class="muted">{{ $sale->sale_no }} · {{ $sale->status->label() }} · {{ $sale->completed_at?->timezone(config('app.timezone'))->format('d M Y H:i') }}</p>
    <p class="muted">Internal Desk POS receipt — not a GST tax invoice, e-invoice, or IRN. The statutory invoice number is issued separately by Desk when numbering is configured.</p>
    @if($sale->statutoryInvoice)
        <p>Statutory GST invoice: {{ $sale->statutoryInvoice->invoice_number }}</p>
    @endif
    <p>
        <strong>{{ $sale->branch?->displayName() }}</strong><br>
        Branch {{ $sale->branch?->codeLabel() }}
        @if($sale->branch?->gstin)<br>GSTIN {{ $sale->branch->gstin }}@endif
    </p>
    <p>
        Bill to: {{ $sale->displayBuyerName() }}<br>
        {{ $sale->customer?->phone }}
        @if($sale->customer?->email)<br>{{ $sale->customer->email }}@endif
        @if($sale->buyer_gstin)<br>Buyer GSTIN {{ $sale->buyer_gstin }}@endif
        @if($sale->billing_address)<br>{{ $sale->billing_address }}@endif
        @if($sale->place_of_supply_state)<br>Place of supply {{ $sale->place_of_supply_state }}@endif
    </p>
    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th>Qty</th>
                <th>Price</th>
                <th>GST %</th>
                <th>Tax</th>
                <th>Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($sale->lines as $line)
                <tr>
                    <td>
                        {{ $line->catalogLabel() }}
                        @if($line->serials->isNotEmpty())
                            <div class="muted">
                                @foreach($line->serials as $assignment)
                                    {{ $assignment->serial?->serial_number }}@if(! $loop->last), @endif
                                @endforeach
                            </div>
                        @endif
                    </td>
                    <td>{{ $line->qty }}</td>
                    <td>{{ number_format((float) $line->unit_price, 2) }}</td>
                    <td>{{ $line->gst_percentage }}</td>
                    <td>{{ number_format((float) $line->tax, 2) }}</td>
                    <td>{{ number_format((float) $line->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if(($serialReplacements ?? collect())->isNotEmpty())
        <div class="muted" style="margin-top: 1rem;">
            @foreach($serialReplacements as $swap)
                <div>Serial Replacement Note: Replaced {{ $swap->originalSerial?->serial_number }} → {{ $swap->replacementSerial?->serial_number }} on {{ $swap->executed_at?->timezone('Asia/Kolkata')->format('d M Y') }}</div>
            @endforeach
        </div>
    @endif
    <div class="totals">
        <div>Subtotal {{ number_format((float) $sale->subtotal, 2) }}</div>
        <div>Discount {{ number_format((float) $sale->discount, 2) }}</div>
        <div>Tax {{ number_format((float) $sale->tax, 2) }}</div>
        <div><strong>Total {{ number_format((float) $sale->total, 2) }}</strong></div>
        <div class="muted">
            @if(\App\Support\Inventory\PosSalePaymentState::displaysAsPaymentPending($sale))
                Payment pending
                @if($sale->payment_method)
                    · Expected {{ $sale->payment_method }}
                @endif
            @else
                Paid by {{ $sale->payment_method }}
            @endif
        </div>
        @if((float) ($sale->wallet_amount ?? 0) > 0)
            <div class="muted">
                Radium Money {{ number_format((float) $sale->wallet_amount, 2) }}
                @php($walletRemaining = round((float) $sale->total - (float) $sale->wallet_amount, 2))
                @if($walletRemaining > 0.001)
                    · Remaining {{ number_format($walletRemaining, 2) }}
                    @if($sale->payment_method)
                        via {{ $sale->payment_method }}
                    @endif
                @endif
            </div>
        @endif
        @if($sale->upiIntent)
            <div class="muted">
                UPI {{ $sale->upiIntent->public_ref }}
                · {{ $sale->upiIntent->receivingAccountLabel() }}
                @if($sale->payment_reference)
                    · UTR {{ $sale->payment_reference }}
                @endif
            </div>
        @elseif($sale->payment_reference && ! \App\Support\Inventory\PosSalePaymentState::displaysAsPaymentPending($sale))
            <div class="muted">Ref {{ $sale->payment_reference }}</div>
        @endif
    </div>
</body>
</html>
