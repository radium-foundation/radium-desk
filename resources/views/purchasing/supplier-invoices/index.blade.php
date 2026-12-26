@extends('layouts.app')

@section('title', 'Supplier Invoices')

@section('content')
    <div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <p class="text-muted small text-uppercase fw-semibold mb-1">Purchasing</p>
            <h1 class="h3 mb-1">Supplier Invoices</h1>
        </div>
        @can(\Database\Seeders\RolePermissionSeeder::PERMISSION_PURCHASE_INVOICE)
            <a href="{{ route('purchasing.purchase-orders.index') }}" class="btn btn-outline-secondary">Upload via PO</a>
        @endcan
    </div>

    @include('purchasing.partials.workspace-nav', ['active' => 'supplier_invoices'])

    <form method="GET" class="row g-2 mb-3 align-items-center">
        <div class="col-md-4">
            <input type="text" name="q" class="form-control" value="{{ $filters['q'] ?? '' }}" placeholder="Search invoice number...">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-outline-secondary">Search</button>
        </div>
        @if(filled($filters['q'] ?? null))
            <div class="col-auto">
                <a href="{{ route('purchasing.supplier-invoices.index') }}" class="small">Reset</a>
            </div>
        @endif
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Invoice #</th>
                        <th>Vendor</th>
                        <th>PO</th>
                        <th>Date</th>
                        <th class="text-end">Amount</th>
                        <th>Payment</th>
                        <th>File</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($invoices as $invoice)
                        @php
                            $paymentBadge = match ($invoice->payment_status) {
                                \App\Enums\PurchasePaymentStatus::Paid => 'bg-success-subtle text-success-emphasis border',
                                \App\Enums\PurchasePaymentStatus::PartiallyPaid => 'bg-warning-subtle text-warning-emphasis border',
                                default => 'bg-secondary-subtle text-secondary-emphasis border',
                            };
                        @endphp
                        <tr>
                            <td>{{ $invoice->supplier_invoice_number }}</td>
                            <td>{{ $invoice->vendor->business_name }}</td>
                            <td>
                                <a href="{{ route('purchasing.purchase-orders.show', $invoice->purchaseOrder) }}" class="text-decoration-none">
                                    {{ $invoice->purchaseOrder->po_number }}
                                </a>
                            </td>
                            <td>{{ $invoice->invoice_date->format('Y-m-d') }}</td>
                            <td class="text-end">₹{{ number_format((float) $invoice->invoice_amount, 2) }}</td>
                            <td>
                                <span class="badge {{ $paymentBadge }}">{{ $invoice->payment_status->label() }}</span>
                            </td>
                            <td>
                                @if($invoice->documents->isNotEmpty())
                                    @php
                                        $document = $invoice->documents->first();
                                        $cleanFilename = $document->displayFilenameForInvoice($invoice);
                                    @endphp
                                    <a
                                        href="{{ route('purchasing.supplier-invoices.documents.download', [$invoice, $document]) }}"
                                        class="d-inline-flex align-items-center gap-1 text-decoration-none"
                                        target="_blank"
                                        rel="noopener"
                                        title="{{ $cleanFilename }}"
                                    >
                                        @include('purchasing.partials.pdf-icon')
                                        <span class="badge bg-danger-subtle text-danger-emphasis border">PDF</span>
                                    </a>
                                @else
                                    <span class="text-muted small">No file</span>
                                @endif
                            </td>
                            <td><a href="{{ route('purchasing.supplier-invoices.show', $invoice) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-muted p-4">No supplier invoices yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $invoices->links() }}</div>
@endsection