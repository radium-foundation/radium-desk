@extends('layouts.app')

@section('title', 'Record supplier invoice')

@section('content')
    @php
        $defaultReceiptId = old('goods_receipt_id', $receipts->count() === 1 ? (string) $receipts->first()->id : '');
    @endphp

    <div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <p class="text-muted small text-uppercase fw-semibold mb-1">Purchasing</p>
            <h1 class="h3 mb-1">Supplier invoice for {{ $purchaseOrder->po_number }}</h1>
        </div>
        <a href="{{ route('purchasing.purchase-orders.show', $purchaseOrder) }}" class="btn btn-outline-secondary btn-sm">Back to PO</a>
    </div>

    @include('purchasing.partials.workspace-nav', ['active' => 'supplier_invoices'])

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-3">
            <div class="row g-3 small">
                <div class="col-md-3">
                    <span class="text-muted d-block">Vendor</span>
                    <span class="fw-semibold">{{ $purchaseOrder->vendor->business_name }}</span>
                </div>
                <div class="col-md-3">
                    <span class="text-muted d-block">PO subtotal</span>
                    <span>₹{{ number_format((float) $purchaseOrder->subtotal, 2) }}</span>
                </div>
                <div class="col-md-3">
                    <span class="text-muted d-block">PO tax</span>
                    <span>₹{{ number_format((float) $purchaseOrder->tax_total, 2) }}</span>
                </div>
                <div class="col-md-3">
                    <span class="text-muted d-block">PO grand total</span>
                    <span class="fw-bold">₹{{ number_format((float) $purchaseOrder->grand_total, 2) }}</span>
                </div>
            </div>
        </div>
    </div>

    <form method="POST" action="{{ route('purchasing.supplier-invoices.store', $purchaseOrder) }}" enctype="multipart/form-data" class="card border-0 shadow-sm p-4">
        @csrf
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label">Supplier invoice number</label>
                <input type="text" name="supplier_invoice_number" class="form-control @error('supplier_invoice_number') is-invalid @enderror" value="{{ old('supplier_invoice_number') }}" required>
                @error('supplier_invoice_number')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Invoice date</label>
                <input type="date" name="invoice_date" class="form-control @error('invoice_date') is-invalid @enderror" value="{{ old('invoice_date', now()->toDateString()) }}" required>
                @error('invoice_date')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Invoice amount</label>
                <input type="number" step="0.01" name="invoice_amount" class="form-control @error('invoice_amount') is-invalid @enderror" value="{{ old('invoice_amount', number_format((float) $purchaseOrder->grand_total, 2, '.', '')) }}" required>
                <div class="form-text">Grand total incl. GST (prefilled from PO, editable)</div>
                @error('invoice_amount')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Goods receipt (optional)</label>
                <select name="goods_receipt_id" class="form-select @error('goods_receipt_id') is-invalid @enderror">
                    <option value="" @selected($defaultReceiptId === '')>—</option>
                    @foreach($receipts as $receipt)
                        <option value="{{ $receipt->id }}" @selected((string) $defaultReceiptId === (string) $receipt->id)>{{ $receipt->receipt_number }}</option>
                    @endforeach
                </select>
                @error('goods_receipt_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Taxable amount</label>
                <input type="number" step="0.01" name="taxable_amount" class="form-control @error('taxable_amount') is-invalid @enderror" value="{{ old('taxable_amount', number_format((float) $purchaseOrder->subtotal, 2, '.', '')) }}">
                <div class="form-text">Pre-tax subtotal (prefilled from PO, editable)</div>
                @error('taxable_amount')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Upload document</label>
                <input type="file" name="document" class="form-control @error('document') is-invalid @enderror" accept=".pdf,.jpg,.jpeg,.png,.webp">
                <div class="form-text">PDF or image, max 10 MB.</div>
                @error('document')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-12">
                <label class="form-label">Notes</label>
                <textarea name="notes" class="form-control @error('notes') is-invalid @enderror" rows="2">{{ old('notes') }}</textarea>
                @error('notes')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-4">
            <button type="submit" class="btn btn-primary">Record invoice</button>
            <a href="{{ route('purchasing.purchase-orders.show', $purchaseOrder) }}" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
@endsection