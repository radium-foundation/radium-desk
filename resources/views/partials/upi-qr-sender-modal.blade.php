@auth
    @php
        $deskUpiEmbeddedAccounts = \App\Http\Controllers\Upi\UpiPaymentRequestController::embeddedReceivingAccountsJson();
    @endphp
    <script>
        window.__deskUpiAccounts = @json($deskUpiEmbeddedAccounts);
    </script>
@endauth
<div class="modal fade" id="upiQrSenderModal" tabindex="-1" aria-labelledby="upiQrSenderModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="upiQrSenderModalLabel">Send UPI QR</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="upiQrSenderForm">
                    <div class="mb-3">
                        <label class="form-label" for="upiQrCustomerName">Customer name</label>
                        <input type="text" class="form-control" id="upiQrCustomerName" name="customer_name" required maxlength="160">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="upiQrCustomerPhone">Phone</label>
                        <input type="text" class="form-control" id="upiQrCustomerPhone" name="customer_phone" required maxlength="20">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="upiQrOrderId">Order ID (optional)</label>
                        <input type="text" class="form-control" id="upiQrOrderId" name="order_id" maxlength="64" autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="upiQrAmount">Amount (Rs)</label>
                        <input type="number" step="0.01" min="0.01" class="form-control" id="upiQrAmount" name="amount" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="upiQrBankAccount">Receiving account</label>
                        <select class="form-select" id="upiQrBankAccount" name="finance_bank_account_id"></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="upiQrNote">Note (optional)</label>
                        <input type="text" class="form-control" id="upiQrNote" name="note" maxlength="255">
                    </div>
                    <div class="alert alert-danger d-none" id="upiQrSenderError" role="alert"></div>
                    <div id="upiQrRecentRequests" class="small text-muted mb-3" hidden></div>
                </form>
            </div>
            <div class="modal-footer flex-wrap gap-2">
                <button type="button" class="btn btn-success" id="upiQrSendWhatsAppBtn">Send on WhatsApp</button>
                <button type="button" class="btn btn-outline-primary" id="upiQrDownloadBtn">Download QR PNG</button>
                <button type="button" class="btn btn-outline-secondary" id="upiQrCopyDetailsBtn">Copy UPI Details</button>
            </div>
        </div>
    </div>
</div>