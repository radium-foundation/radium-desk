@php
    $startekActivationEnabled = (bool) config('startek.activation_enabled', false);
@endphp
<section class="card border-0 shadow-sm mb-4" id="startek-acpl-panel"
         data-wallet-url="{{ route('oem.startek.wallet') }}"
         data-quote-url="{{ route('oem.startek.quote-preview') }}"
         data-lookup-url="{{ route('oem.startek.lookup') }}"
         data-activate-preview-url="{{ route('oem.startek.activate-preview') }}"
         data-activate-url="{{ route('oem.startek.activate') }}"
         data-activation-enabled="{{ $startekActivationEnabled ? '1' : '0' }}">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h2 class="h5 mb-1">Startek ACPL</h2>
                <p class="text-muted small mb-0">Wallet, renewal quote preview (read-only), and gated device activation (Phase 2).</p>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="startek-acpl-refresh-wallet">Refresh wallet</button>
        </div>
        <div class="row g-3">
            <div class="col-md-4">
                <div class="text-muted small">Available credit</div>
                <div class="fs-5 fw-semibold tabular-nums" id="startek-acpl-wallet-balance">—</div>
                <div class="small text-muted" id="startek-acpl-wallet-meta"></div>
            </div>
            <div class="col-md-8">
                <label class="form-label small" for="startek-acpl-quote-serials">Quote preview serials</label>
                <div class="input-group">
                    <input type="text" class="form-control form-control-sm" id="startek-acpl-quote-serials" placeholder="M2400000001" autocomplete="off" />
                    <select class="form-select form-select-sm" id="startek-acpl-quote-plan" style="max-width: 7rem;">
                        <option value="1Y">1 year</option>
                        <option value="2Y">2 years</option>
                        <option value="1W">Warranty</option>
                    </select>
                    <button type="button" class="btn btn-primary btn-sm" id="startek-acpl-quote-run">Get summary</button>
                </div>
                <pre class="small bg-light border rounded p-2 mt-2 mb-0" id="startek-acpl-quote-result" style="max-height: 12rem; overflow: auto;">Quote not loaded.</pre>
            </div>
        </div>

        <hr class="my-4">

        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <h3 class="h6 mb-0">Device Activation (Phase 2)</h3>
            @unless ($startekActivationEnabled)
                <span class="badge text-bg-secondary">Disabled in .env</span>
            @endunless
        </div>
        <p class="text-muted small">Step 1 checks ACPL eligibility (lookup + dry-run). Step 2 performs a live portal activation only when <code>STARTEK_ACPL_ACTIVATION_ENABLED=true</code>.</p>

        <div class="row g-3">
            <div class="col-md-5">
                <label class="form-label small" for="startek-acpl-activation-serial">Serial number</label>
                <input type="text" class="form-control form-control-sm" id="startek-acpl-activation-serial" placeholder="M240353772" autocomplete="off" />
            </div>
            <div class="col-md-5">
                <label class="form-label small" for="startek-acpl-activation-invoice">Customer invoice reference</label>
                <input type="text" class="form-control form-control-sm" id="startek-acpl-activation-invoice" placeholder="INV-12345" autocomplete="off" />
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="button" class="btn btn-outline-primary btn-sm w-100" id="startek-acpl-activation-preview">Check &amp; Preview Activation</button>
            </div>
        </div>

        <pre class="small bg-light border rounded p-2 mt-2 mb-3" id="startek-acpl-activation-preview-result" style="max-height: 14rem; overflow: auto;">Run step 1 to preview activation.</pre>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button"
                    class="btn btn-danger btn-sm"
                    id="startek-acpl-activation-confirm"
                    @unless ($startekActivationEnabled) disabled aria-disabled="true" @endunless>
                Confirm &amp; Activate Device
            </button>
            <span class="small text-muted" id="startek-acpl-activation-status"></span>
        </div>
    </div>
</section>
<script>
(() => {
    const panel = document.getElementById('startek-acpl-panel');
    if (!panel) return;
    const walletUrl = panel.dataset.walletUrl;
    const quoteUrl = panel.dataset.quoteUrl;
    const lookupUrl = panel.dataset.lookupUrl;
    const activatePreviewUrl = panel.dataset.activatePreviewUrl;
    const activateUrl = panel.dataset.activateUrl;
    const activationEnabled = panel.dataset.activationEnabled === '1';
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const balanceEl = document.getElementById('startek-acpl-wallet-balance');
    const walletMeta = document.getElementById('startek-acpl-wallet-meta');
    const quoteOut = document.getElementById('startek-acpl-quote-result');
    const previewOut = document.getElementById('startek-acpl-activation-preview-result');
    const activationStatus = document.getElementById('startek-acpl-activation-status');
    const confirmBtn = document.getElementById('startek-acpl-activation-confirm');
    let activateInFlight = false;

    const jsonHeaders = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': token,
        'X-Requested-With': 'XMLHttpRequest',
    };

    const loadWallet = async (refresh = false) => {
        const url = refresh ? `${walletUrl}?refresh=1` : walletUrl;
        const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        const body = await res.json().catch(() => ({}));
        if (!res.ok) {
            balanceEl.textContent = 'Unavailable';
            walletMeta.textContent = body.message ?? 'Request failed';
            return;
        }
        if (!body.enabled) {
            balanceEl.textContent = 'Disabled';
            walletMeta.textContent = body.message ?? 'Integration disabled';
            return;
        }
        balanceEl.textContent = String(body.wallet?.available_credit ?? '—');
        walletMeta.textContent = body.wallet?.from_cache ? 'Cached wallet snapshot' : 'Live wallet snapshot';
    };

    document.getElementById('startek-acpl-refresh-wallet')?.addEventListener('click', () => void loadWallet(true));
    document.getElementById('startek-acpl-quote-run')?.addEventListener('click', async () => {
        const serials = document.getElementById('startek-acpl-quote-serials')?.value?.trim();
        const plan = document.getElementById('startek-acpl-quote-plan')?.value ?? '1Y';
        if (!serials) {
            quoteOut.textContent = 'Enter at least one serial.';
            return;
        }
        const res = await fetch(quoteUrl, {
            method: 'POST',
            headers: jsonHeaders,
            credentials: 'same-origin',
            body: JSON.stringify({ serials: serials.split(/[\s,]+/).filter(Boolean), plan }),
        });
        const body = await res.json().catch(() => ({}));
        quoteOut.textContent = JSON.stringify(body, null, 2);
    });

    document.getElementById('startek-acpl-activation-preview')?.addEventListener('click', async () => {
        const serial = document.getElementById('startek-acpl-activation-serial')?.value?.trim();
        const invoice = document.getElementById('startek-acpl-activation-invoice')?.value?.trim() ?? '';
        if (!serial) {
            previewOut.textContent = 'Enter a serial number.';
            return;
        }
        activationStatus.textContent = 'Running lookup + dry-run preview…';

        const lookupRes = await fetch(lookupUrl, {
            method: 'POST',
            headers: jsonHeaders,
            credentials: 'same-origin',
            body: JSON.stringify({ serial_number: serial }),
        });
        const lookupBody = await lookupRes.json().catch(() => ({}));

        const previewRes = await fetch(activatePreviewUrl, {
            method: 'POST',
            headers: jsonHeaders,
            credentials: 'same-origin',
            body: JSON.stringify({ serial_number: serial, invoice_reference: invoice || null }),
        });
        const previewBody = await previewRes.json().catch(() => ({}));

        previewOut.textContent = JSON.stringify({ lookup: lookupBody, preview: previewBody }, null, 2);
        activationStatus.textContent = previewBody.result?.activation_allowed
            ? 'Eligible for activation (step 2).'
            : (previewBody.result?.message ?? 'Preview complete.');
    });

    confirmBtn?.addEventListener('click', async () => {
        if (!activationEnabled || activateInFlight) {
            return;
        }
        const serial = document.getElementById('startek-acpl-activation-serial')?.value?.trim();
        const invoice = document.getElementById('startek-acpl-activation-invoice')?.value?.trim();
        if (!serial || !invoice) {
            activationStatus.textContent = 'Serial and invoice reference are required.';
            return;
        }
        if (!window.confirm(`Activate ${serial} on live ACPL? This can debit your wallet.`)) {
            return;
        }

        activateInFlight = true;
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Activating…';
        activationStatus.textContent = 'Submitting live activation…';

        try {
            const res = await fetch(activateUrl, {
                method: 'POST',
                headers: jsonHeaders,
                credentials: 'same-origin',
                body: JSON.stringify({
                    serial_number: serial,
                    invoice_reference: invoice,
                    confirm: true,
                }),
            });
            const body = await res.json().catch(() => ({}));
            previewOut.textContent = JSON.stringify(body, null, 2);
            if (body.result?.oem_reference) {
                activationStatus.textContent = `Activation ${body.result.status}: OEM ref ${body.result.oem_reference}`;
            } else {
                activationStatus.textContent = body.message ?? body.result?.message ?? `HTTP ${res.status}`;
            }
            if (res.ok) {
                void loadWallet(true);
            }
        } finally {
            activateInFlight = false;
            confirmBtn.disabled = !activationEnabled;
            confirmBtn.textContent = 'Confirm & Activate Device';
        }
    });

    void loadWallet(false);
})();
</script>