<section class="card border-0 shadow-sm mb-4" id="startek-acpl-panel"
         data-wallet-url="{{ route('oem.startek.wallet') }}"
         data-quote-url="{{ route('oem.startek.quote-preview') }}">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h2 class="h5 mb-1">Startek ACPL (read-only)</h2>
                <p class="text-muted small mb-0">Live wallet balance and renewal quote preview. No portal commits.</p>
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
    </div>
</section>
<script>
(() => {
    const panel = document.getElementById('startek-acpl-panel');
    if (!panel) return;
    const walletUrl = panel.dataset.walletUrl;
    const quoteUrl = panel.dataset.quoteUrl;
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const balanceEl = document.getElementById('startek-acpl-wallet-balance');
    const walletMeta = document.getElementById('startek-acpl-wallet-meta');
    const quoteOut = document.getElementById('startek-acpl-quote-result');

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
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token,
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({ serials: serials.split(/[\s,]+/).filter(Boolean), plan }),
        });
        const body = await res.json().catch(() => ({}));
        quoteOut.textContent = JSON.stringify(body, null, 2);
    });

    void loadWallet(false);
})();
</script>