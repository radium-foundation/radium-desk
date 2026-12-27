@extends('layouts.app')

@section('title', 'Purchase Orders')

@section('content')
    @include('commerce.partials.list-polish-styles')

    <div class="commerce-list-page">
    @include('purchasing.partials.workspace-nav', ['active' => 'purchase_orders'])

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h1 class="commerce-list-title mb-0">Purchase Orders</h1>
        @can(\Database\Seeders\RolePermissionSeeder::PERMISSION_PURCHASE_CREATE)
            <a href="{{ route('purchasing.purchase-orders.create') }}" class="btn btn-primary btn-sm">New PO</a>
        @endcan
    </div>

    @php
        $poFiltersActive = filled($filters['q'] ?? null)
            || filled($filters['vendor_id'] ?? null)
            || filled($filters['status'] ?? null);
        $reopenPoId = old('redirect_to') === 'purchase_orders_index' ? old('upload_purchase_order_id') : null;
    @endphp
    <form method="GET" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
        <input type="text" name="q" class="form-control form-control-sm" value="{{ $filters['q'] ?? '' }}" placeholder="PO number" aria-label="PO number">
        <select name="vendor_id" class="form-select form-select-sm" aria-label="Vendor">
            <option value="">All vendors</option>
            @foreach($vendors as $vendor)
                <option value="{{ $vendor->id }}" @selected((string)($filters['vendor_id'] ?? '') === (string)$vendor->id)>{{ $vendor->business_name }}</option>
            @endforeach
        </select>
        <select name="status" class="form-select form-select-sm" aria-label="Status">
            <option value="">All statuses</option>
            @foreach(\App\Enums\PurchaseOrderStatus::cases() as $status)
                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>
            @endforeach
        </select>
        <button class="btn btn-outline-secondary btn-sm">Filter</button>
        @if($poFiltersActive)
            <a href="{{ route('purchasing.purchase-orders.index') }}" class="btn btn-link btn-sm text-decoration-none">Clear</a>
        @endif
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th>PO</th>
                        <th>Vendor</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Invoice</th>
                        <th class="text-end">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($orders as $order)
                        @php
                            $poStatusBadge = match ($order->status) {
                                \App\Enums\PurchaseOrderStatus::Received, \App\Enums\PurchaseOrderStatus::Closed => 'bg-success-subtle text-success-emphasis',
                                \App\Enums\PurchaseOrderStatus::Sent, \App\Enums\PurchaseOrderStatus::PartiallyReceived => 'bg-info-subtle text-info-emphasis',
                                \App\Enums\PurchaseOrderStatus::Draft => 'bg-secondary-subtle text-secondary-emphasis',
                                \App\Enums\PurchaseOrderStatus::Cancelled => 'bg-danger-subtle text-danger-emphasis',
                            };
                            $receiptPayload = $order->goodsReceipts->map(fn ($receipt) => [
                                'id' => $receipt->id,
                                'receipt_number' => $receipt->receipt_number,
                            ])->values();
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('purchasing.purchase-orders.show', $order) }}" class="fw-semibold text-decoration-none font-monospace">
                                    {{ $order->po_number }}
                                </a>
                            </td>
                            <td>{{ $order->vendor->business_name }}</td>
                            <td class="text-muted small">{{ $order->po_date->format('Y-m-d') }}</td>
                            <td>
                                <span class="badge rounded-pill {{ $poStatusBadge }}">{{ $order->status->label() }}</span>
                            </td>
                            <td>
                                <div class="d-inline-flex align-items-center gap-1">
                                    @if($order->supplier_invoices_count > 0)
                                        <a href="{{ route('purchasing.purchase-orders.show', [$order, 'tab' => 'payments']) }}" class="badge rounded-pill bg-success-subtle text-success-emphasis text-decoration-none">
                                            @if($order->supplier_invoices_count > 1)
                                                Recorded ({{ $order->supplier_invoices_count }})
                                            @else
                                                Recorded
                                            @endif
                                        </a>
                                    @elseif(! in_array($order->status->value, ['draft', 'cancelled'], true))
                                        <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis">Pending</span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                    @if($order->supplier_invoices_count < 1 && ! in_array($order->status->value, ['draft', 'cancelled'], true))
                                        @can(\Database\Seeders\RolePermissionSeeder::PERMISSION_PURCHASE_INVOICE)
                                            <button type="button"
                                                    class="btn btn-outline-secondary btn-sm commerce-icon-btn"
                                                    title="Upload supplier invoice"
                                                    aria-label="Upload supplier invoice for {{ $order->po_number }}"
                                                    data-po-invoice-upload
                                                    data-po-id="{{ $order->id }}"
                                                    data-po-number="{{ $order->po_number }}"
                                                    data-vendor="{{ $order->vendor->business_name }}"
                                                    data-grand-total="{{ number_format((float) $order->grand_total, 2, '.', '') }}"
                                                    data-subtotal="{{ number_format((float) $order->subtotal, 2, '.', '') }}"
                                                    data-store-url="{{ route('purchasing.supplier-invoices.store', $order) }}"
                                                    data-receipts="{{ $receiptPayload->toJson() }}">
                                                <i class="bi bi-upload" aria-hidden="true"></i>
                                            </button>
                                        @endcan
                                    @endif
                                </div>
                            </td>
                            <td class="text-end font-monospace">₹{{ number_format((float) $order->grand_total, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-muted p-4">No purchase orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $orders->links() }}</div>

    @can(\Database\Seeders\RolePermissionSeeder::PERMISSION_PURCHASE_INVOICE)
        <div class="modal fade" id="poInvoiceUploadModal" tabindex="-1" aria-labelledby="poInvoiceUploadModalLabel" aria-hidden="true"
             data-today="{{ now()->toDateString() }}"
             @if($reopenPoId) data-reopen-po="{{ $reopenPoId }}" @endif>
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow">
                    <form method="POST" id="poInvoiceUploadForm" enctype="multipart/form-data">
                        @csrf
                        <input type="hidden" name="redirect_to" value="purchase_orders_index">
                        <input type="hidden" name="upload_purchase_order_id" id="poInvoiceUploadPoId" value="{{ old('upload_purchase_order_id') }}">
                        <div class="modal-header py-2">
                            <div>
                                <h2 class="modal-title h6 mb-0" id="poInvoiceUploadModalLabel">Upload supplier invoice</h2>
                                <div class="small text-muted" id="poInvoiceUploadMeta"></div>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small mb-1" for="poInvoiceNumber">Supplier invoice number</label>
                                    <input type="text" name="supplier_invoice_number" id="poInvoiceNumber" class="form-control form-control-sm @error('supplier_invoice_number') is-invalid @enderror" value="{{ old('supplier_invoice_number') }}" required>
                                    @error('supplier_invoice_number')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small mb-1" for="poInvoiceDate">Invoice date</label>
                                    <input type="date" name="invoice_date" id="poInvoiceDate" class="form-control form-control-sm @error('invoice_date') is-invalid @enderror" value="{{ old('invoice_date', now()->toDateString()) }}" required>
                                    @error('invoice_date')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small mb-1" for="poInvoiceAmount">Invoice amount</label>
                                    <input type="number" step="0.01" name="invoice_amount" id="poInvoiceAmount" class="form-control form-control-sm @error('invoice_amount') is-invalid @enderror" value="{{ old('invoice_amount') }}" required>
                                    @error('invoice_amount')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small mb-1" for="poInvoiceTaxable">Taxable amount</label>
                                    <input type="number" step="0.01" name="taxable_amount" id="poInvoiceTaxable" class="form-control form-control-sm @error('taxable_amount') is-invalid @enderror" value="{{ old('taxable_amount') }}">
                                    @error('taxable_amount')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small mb-1" for="poInvoiceReceipt">Goods receipt (optional)</label>
                                    <select name="goods_receipt_id" id="poInvoiceReceipt" class="form-select form-select-sm @error('goods_receipt_id') is-invalid @enderror">
                                        <option value="">—</option>
                                    </select>
                                    @error('goods_receipt_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small mb-1" for="poInvoiceDocument">Upload document</label>
                                    <input type="file" name="document" id="poInvoiceDocument" class="form-control form-control-sm @error('document') is-invalid @enderror" accept=".pdf,.jpg,.jpeg,.png,.webp">
                                    @error('document')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-12">
                                    <label class="form-label small mb-1" for="poInvoiceNotes">Notes</label>
                                    <textarea name="notes" id="poInvoiceNotes" class="form-control form-control-sm @error('notes') is-invalid @enderror" rows="2">{{ old('notes') }}</textarea>
                                    @error('notes')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer py-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary btn-sm">Record invoice</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endcan
    </div>
@endsection

@push('scripts')
    <script>
        const initPoInvoiceUploadModal = () => {
            const modalEl = document.getElementById('poInvoiceUploadModal');
            const form = document.getElementById('poInvoiceUploadForm');
            if (!modalEl || !form || !window.bootstrap?.Modal) {
                return;
            }

            const receiptSelect = document.getElementById('poInvoiceReceipt');
            const today = modalEl.getAttribute('data-today') || '';

            const fillReceipts = (receipts, selectedId) => {
                receiptSelect.innerHTML = '<option value="">—</option>';
                receipts.forEach((receipt) => {
                    const option = document.createElement('option');
                    option.value = String(receipt.id);
                    option.textContent = receipt.receipt_number;
                    receiptSelect.appendChild(option);
                });
                if (selectedId) {
                    receiptSelect.value = String(selectedId);
                } else if (receipts.length === 1) {
                    receiptSelect.value = String(receipts[0].id);
                }
            };

            const populateFromButton = (button, preserveOld) => {
                form.action = button.getAttribute('data-store-url') || '';
                document.getElementById('poInvoiceUploadPoId').value = button.getAttribute('data-po-id') || '';
                document.getElementById('poInvoiceUploadMeta').textContent = [
                    button.getAttribute('data-po-number') || '',
                    button.getAttribute('data-vendor') || '',
                ].filter(Boolean).join(' · ');

                let receipts = [];
                try {
                    receipts = JSON.parse(button.getAttribute('data-receipts') || '[]');
                } catch (error) {
                    receipts = [];
                }

                if (!preserveOld) {
                    document.getElementById('poInvoiceNumber').value = '';
                    document.getElementById('poInvoiceDate').value = today;
                    document.getElementById('poInvoiceAmount').value = button.getAttribute('data-grand-total') || '';
                    document.getElementById('poInvoiceTaxable').value = button.getAttribute('data-subtotal') || '';
                    document.getElementById('poInvoiceNotes').value = '';
                    document.getElementById('poInvoiceDocument').value = '';
                    fillReceipts(receipts, '');
                } else {
                    fillReceipts(receipts, receiptSelect.value);
                }
            };

            document.querySelectorAll('[data-po-invoice-upload]').forEach((button) => {
                button.addEventListener('click', () => {
                    populateFromButton(button, false);
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                });
            });

            const reopenPoId = modalEl.getAttribute('data-reopen-po');
            if (reopenPoId) {
                const button = document.querySelector('[data-po-invoice-upload][data-po-id="' + reopenPoId + '"]');
                if (button) {
                    populateFromButton(button, true);
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }
            }
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initPoInvoiceUploadModal);
        } else {
            initPoInvoiceUploadModal();
        }
    </script>
@endpush
