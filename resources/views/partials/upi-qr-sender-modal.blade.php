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
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="upiQrCustomerName">Customer name</label>
                            <input type="text" class="form-control" id="upiQrCustomerName" name="customer_name" required maxlength="160">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="upiQrCustomerPhone">Phone</label>
                            <input type="text" class="form-control" id="upiQrCustomerPhone" name="customer_phone" required maxlength="20">
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="upiQrOrderId">Order ID (optional)</label>
                            <input type="text" class="form-control" id="upiQrOrderId" name="order_id" maxlength="64" autocomplete="off">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="upiQrAmount">Amount (₹)</label>
                            <input type="number" step="0.01" min="0.01" class="form-control" id="upiQrAmount" name="amount" required>
                        </div>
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
            <div class="modal-footer flex-column align-items-stretch gap-2">
                <button type="button" class="btn btn-success w-100" id="upiQrSendWhatsAppBtn">Send on WhatsApp</button>
                <div class="row g-2 w-100 m-0">
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-primary w-100" id="upiQrDownloadBtn">Download QR</button>
                    </div>
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-secondary w-100" id="upiQrCopyDetailsBtn">Copy Message</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>