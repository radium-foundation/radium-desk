@auth
    @php
        $deskUpiEmbeddedAccounts = \App\Http\Controllers\Upi\UpiPaymentRequestController::embeddedReceivingAccountsJson();
    @endphp
    <script>
        window.__deskUpiAccounts = @json($deskUpiEmbeddedAccounts);
    </script>
@endauth
<div class="modal fade" id="upiQrSenderModal" tabindex="-1" aria-labelledby="upiQrSenderModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm modal-dialog-scrollable">
        <div class="modal-content upi-qr-sender-modal">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0" id="upiQrSenderModalLabel">Send UPI QR</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body py-2">
                <form id="upiQrSenderForm">
                    <div class="row g-2 mb-2">
                        <div class="col-sm-6">
                            <label class="form-label form-label-sm mb-1" for="upiQrCustomerName">Customer name</label>
                            <input type="text" class="form-control form-control-sm" id="upiQrCustomerName" name="customer_name" required maxlength="160">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label form-label-sm mb-1" for="upiQrCustomerPhone">Phone</label>
                            <input type="text" class="form-control form-control-sm" id="upiQrCustomerPhone" name="customer_phone" required maxlength="20">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label form-label-sm mb-1" for="upiQrAmount">Amount (₹)</label>
                        <input type="number" step="0.01" min="0.01" class="form-control form-control-sm" id="upiQrAmount" name="amount" required>
                    </div>
                    <div class="mb-2">
                        <span class="form-label form-label-sm d-block mb-1">Receiving account</span>
                        <div class="btn-group btn-group-sm w-100 upi-qr-bank-toggle" role="group" id="upiQrBankAccountToggle" aria-label="Receiving account"></div>
                        <select class="visually-hidden" id="upiQrBankAccount" name="finance_bank_account_id" tabindex="-1" aria-hidden="true"></select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label form-label-sm mb-1" for="upiQrNote">Note (optional)</label>
                        <input type="text" class="form-control form-control-sm" id="upiQrNote" name="note" maxlength="255">
                    </div>
                    <div class="alert alert-danger d-none py-2 small" id="upiQrSenderError" role="alert"></div>
                    <div id="upiQrRecentRequests" class="small text-muted mb-0" hidden></div>
                </form>
            </div>
            <div class="modal-footer flex-column align-items-stretch gap-2 py-2">
                <button type="button" class="btn btn-success btn-sm w-100" id="upiQrSendWhatsAppBtn">Send on WhatsApp</button>
                <div class="row g-2 w-100 m-0">
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-primary btn-sm w-100" id="upiQrDownloadBtn">Download QR</button>
                    </div>
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-secondary btn-sm w-100" id="upiQrCopyDetailsBtn">Copy Message</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>