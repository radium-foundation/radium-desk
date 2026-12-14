@php
    $startekActivationEnabled = (bool) config('startek.activation_enabled', false);
    $startekRenewalEnabled = config('startek.renewal_enabled') === true;
@endphp
<section class="card border-0 shadow-sm mb-4" id="startek-acpl-panel"
         data-wallet-url="{{ route('oem.startek.wallet') }}"
         data-quote-url="{{ route('oem.startek.quote-preview') }}"
         data-lookup-url="{{ route('oem.startek.lookup') }}"
         data-activate-preview-url="{{ route('oem.startek.activate-preview') }}"
         data-activate-url="{{ route('oem.startek.activate') }}"
         data-activation-enabled="{{ $startekActivationEnabled ? '1' : '0' }}"
         data-renew-preview-url="{{ route('oem.startek.renew-preview') }}"
         data-renew-url="{{ route('oem.startek.renew') }}"
         data-renewal-enabled="{{ $startekRenewalEnabled ? '1' : '0' }}">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h2 class="h5 mb-1">Startek ACPL</h2>
                <p class="text-muted small mb-0">Wallet, renewal quote preview (read-only), gated device activation (Phase 2), and gated RD service renewal (Phase 3).</p>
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

        <hr class="my-4">

        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <h3 class="h6 mb-0">RD Service Renewal (Phase 3)</h3>
            @if ($startekRenewalEnabled)
                <span class="badge text-bg-success">Enabled</span>
            @else
                <span class="badge text-bg-secondary">Disabled in .env</span>
            @endif
        </div>
        <p class="text-muted small">Step 1 previews eligibility and the exact payable amount. Step 2 extends RD validity on ACPL only when <code>STARTEK_ACPL_RENEWAL_ENABLED=true</code> and the preview is still valid.</p>

        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label small" for="startek-acpl-renewal-serial">Serial number</label>
                <input type="text" class="form-control form-control-sm" id="startek-acpl-renewal-serial" placeholder="M240402077" autocomplete="off" />
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="startek-acpl-renewal-plan">Plan</label>
                <select class="form-select form-select-sm" id="startek-acpl-renewal-plan">
                    <option value="1Y">1 year (1Y)</option>
                    <option value="2Y">2 years (2Y)</option>
                    <option value="1W">1Y Warranty (1W)</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="startek-acpl-renewal-order">Order reference</label>
                <input type="text" class="form-control form-control-sm" id="startek-acpl-renewal-order" placeholder="RDS11760" autocomplete="off" />
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="button" class="btn btn-outline-primary btn-sm w-100" id="startek-acpl-renewal-preview">Check &amp; Preview Renewal</button>
            </div>
        </div>

        <div class="small border rounded p-2 mt-2 mb-2 d-none" id="startek-acpl-renewal-summary"></div>
        <details class="small mb-3">
            <summary>Raw response</summary>
            <pre class="small bg-light border rounded p-2 mt-2 mb-0" id="startek-acpl-renewal-preview-result" style="max-height: 14rem; overflow: auto;">Run step 1 to preview renewal.</pre>
        </details>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button"
                    class="btn btn-danger btn-sm"
                    id="startek-acpl-renewal-confirm"
                    disabled
                    aria-disabled="true">
                Confirm &amp; Extend RD Validity
            </button>
            <span class="small text-muted" id="startek-acpl-renewal-status"></span>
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
    const renewPreviewUrl = panel.dataset.renewPreviewUrl;
    const renewUrl = panel.dataset.renewUrl;
    const activationEnabled = panel.dataset.activationEnabled === '1';
    const renewalEnabled = panel.dataset.renewalEnabled === '1';
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const balanceEl = document.getElementById('startek-acpl-wallet-balance');
    const walletMeta = document.getElementById('startek-acpl-wallet-meta');
    const quoteOut = document.getElementById('startek-acpl-quote-result');
    const previewOut = document.getElementById('startek-acpl-activation-preview-result');
    const activationStatus = document.getElementById('startek-acpl-activation-status');
    const confirmBtn = document.getElementById('startek-acpl-activation-confirm');
    const renewalSummary = document.getElementById('startek-acpl-renewal-summary');
    const renewalPreviewOut = document.getElementById('startek-acpl-renewal-preview-result');
    const renewalStatus = document.getElementById('startek-acpl-renewal-status');
    const renewalConfirmBtn = document.getElementById('startek-acpl-renewal-confirm');
    let activateInFlight = false;
    let renewInFlight = false;
    let renewalPreview = null;

    const inr = (value) => {
        const amount = Number(value);
        if (!Number.isFinite(amount)) return '—';
        return '₹' + amount.toFixed(2);
    };

    const renewalField = (id) => document.getElementById(id)?.value?.trim() ?? '';

    const clearRenewalPreview = () => {
        renewalPreview = null;
        if (renewalConfirmBtn) {
            renewalConfirmBtn.disabled = true;
            renewalConfirmBtn.setAttribute('aria-disabled', 'true');
        }
    };

    const renderRenewalSummary = (result) => {
        if (!renewalSummary) return;
        const quote = result?.quote ?? {};
        const validity = result?.previous_validity_date || result?.device?.validity_date || '—';
        const allowed = result?.renewal_allowed === true;
        const lines = [
            `Eligibility: ${allowed ? 'Eligible' : 'Not eligible'} (${result?.status ?? 'unknown'})`,
            `Current validity: ${validity}`,
            `Self / other count: ${quote.self_count ?? '—'} / ${quote.other_count ?? '—'}`,
            `Total payable: ${inr(result?.total_payable)}`,
            `Wallet: ${inr(result?.wallet_before)} → ${inr(result?.wallet_after)}`,
        ];
        if (result?.message) {
            lines.push(`Message: ${result.message}`);
        }
        renewalSummary.classList.remove('d-none');
        renewalSummary.replaceChildren();
        lines.forEach((line) => {
            const row = document.createElement('div');
            row.textContent = line;
            renewalSummary.appendChild(row);
        });
    };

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

    ['startek-acpl-renewal-serial', 'startek-acpl-renewal-plan', 'startek-acpl-renewal-order'].forEach((id) => {
        document.getElementById(id)?.addEventListener('input', clearRenewalPreview);
        document.getElementById(id)?.addEventListener('change', clearRenewalPreview);
    });

    document.getElementById('startek-acpl-renewal-preview')?.addEventListener('click', async () => {
        const serial = renewalField('startek-acpl-renewal-serial');
        const plan = document.getElementById('startek-acpl-renewal-plan')?.value ?? '1Y';
        const orderReference = renewalField('startek-acpl-renewal-order');
        clearRenewalPreview();
        if (!serial) {
            if (renewalPreviewOut) renewalPreviewOut.textContent = 'Enter a serial number.';
            if (renewalStatus) renewalStatus.textContent = 'Serial number is required.';
            return;
        }
        if (renewalStatus) renewalStatus.textContent = 'Checking eligibility and payable amount…';

        const res = await fetch(renewPreviewUrl, {
            method: 'POST',
            headers: jsonHeaders,
            credentials: 'same-origin',
            body: JSON.stringify({
                serial_number: serial,
                plan,
                order_reference: orderReference || null,
            }),
        });
        const body = await res.json().catch(() => ({}));
        const result = body.result ?? {};
        if (renewalPreviewOut) renewalPreviewOut.textContent = JSON.stringify(body, null, 2);
        renderRenewalSummary(result);

        const canConfirm = renewalEnabled && result.renewal_allowed === true && typeof result.preview_token === 'string' && result.preview_token !== '';
        if (canConfirm) {
            renewalPreview = {
                serial: result.serial || serial,
                plan: result.plan || plan,
                orderReference,
                token: result.preview_token,
                totalPayable: result.total_payable,
            };
            if (renewalConfirmBtn) {
                renewalConfirmBtn.disabled = false;
                renewalConfirmBtn.setAttribute('aria-disabled', 'false');
            }
            if (renewalStatus) renewalStatus.textContent = 'Eligible. Review the amount, then confirm to extend RD validity.';
            return;
        }

        if (renewalStatus) {
            renewalStatus.textContent = result.message
                || (renewalEnabled ? 'Preview complete. Renewal is not allowed.' : 'Preview only. Renewal is disabled in .env.');
        }
    });

    renewalConfirmBtn?.addEventListener('click', async () => {
        if (!renewalEnabled || renewInFlight || !renewalPreview?.token) {
            return;
        }
        const amountLabel = inr(renewalPreview.totalPayable);
        if (!window.confirm(`Extend RD validity for ${renewalPreview.serial} (${renewalPreview.plan}) for ${amountLabel}? This will debit the ACPL wallet.`)) {
            return;
        }

        renewInFlight = true;
        renewalConfirmBtn.disabled = true;
        renewalConfirmBtn.textContent = 'Extending…';
        if (renewalStatus) renewalStatus.textContent = 'Submitting RD service renewal…';

        try {
            const res = await fetch(renewUrl, {
                method: 'POST',
                headers: jsonHeaders,
                credentials: 'same-origin',
                body: JSON.stringify({
                    serial_number: renewalPreview.serial,
                    plan: renewalPreview.plan,
                    order_reference: renewalPreview.orderReference || null,
                    preview_token: renewalPreview.token,
                    confirm: true,
                }),
            });
            const body = await res.json().catch(() => ({}));
            if (renewalPreviewOut) renewalPreviewOut.textContent = JSON.stringify(body, null, 2);
            if (body.result) renderRenewalSummary(body.result);
            if (body.result?.new_validity_date) {
                if (renewalStatus) renewalStatus.textContent = `Renewed through ${body.result.new_validity_date}. OEM ref ${body.result.oem_reference ?? '—'}.`;
            } else if (renewalStatus) {
                renewalStatus.textContent = body.message ?? body.result?.message ?? `HTTP ${res.status}`;
            }
            if (res.ok) {
                void loadWallet(true);
            }
        } finally {
            renewInFlight = false;
            renewalPreview = null;
            renewalConfirmBtn.disabled = true;
            renewalConfirmBtn.setAttribute('aria-disabled', 'true');
            renewalConfirmBtn.textContent = 'Confirm & Extend RD Validity';
        }
    });

    void loadWallet(false);
})();
</script>