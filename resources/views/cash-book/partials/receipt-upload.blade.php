<div class="col-12" id="cash-book-receipt-block">
    <label class="form-label fw-semibold">Receipt</label>
    <p class="text-muted small mb-2">
        Optional below ₹{{ number_format($receiptRequiredThreshold ?? 500) }};
        required for cash expenses of ₹{{ number_format($receiptRequiredThreshold ?? 500) }} or more.
    </p>
    <input type="file" name="receipt" class="d-none" id="cash-receipt-canonical" accept="image/*,application/pdf">
    <div class="d-flex flex-wrap gap-2 mb-2">
        <label class="btn btn-lg btn-outline-primary flex-fill">
            📷 Take Photo
            <input type="file" class="d-none" accept="image/*" capture="environment" data-cash-receipt-input>
        </label>
        <label class="btn btn-lg btn-outline-secondary flex-fill">
            📎 Upload File / PDF
            <input type="file" class="d-none" accept="image/*,application/pdf" data-cash-receipt-input>
        </label>
    </div>
    <div class="d-none align-items-center gap-2 mb-2" id="cash-receipt-preview">
        <img src="" alt="" class="rounded border" style="max-height: 120px;" id="cash-receipt-thumb">
        <span class="small text-muted" id="cash-receipt-filename"></span>
        <button type="button" class="btn btn-sm btn-outline-danger" id="cash-receipt-remove">Remove</button>
    </div>
    @error('receipt')
        <div class="text-danger small">{{ $message }}</div>
    @enderror
</div>

@once
    @push('scripts')
        <script>
            (() => {
                const block = document.getElementById('cash-book-receipt-block');
                if (!block) return;

                const canonical = document.getElementById('cash-receipt-canonical');
                const preview = document.getElementById('cash-receipt-preview');
                const thumb = document.getElementById('cash-receipt-thumb');
                const filenameEl = document.getElementById('cash-receipt-filename');
                const removeBtn = document.getElementById('cash-receipt-remove');

                const compressImage = (file) => new Promise((resolve) => {
                    if (!file.type.startsWith('image/') || file.size <= 300 * 1024) {
                        resolve(file);
                        return;
                    }
                    const img = new Image();
                    const url = URL.createObjectURL(file);
                    img.onload = () => {
                        const maxW = 1600;
                        let w = img.width;
                        let h = img.height;
                        if (w > maxW) {
                            h = Math.round(h * (maxW / w));
                            w = maxW;
                        }
                        const canvas = document.createElement('canvas');
                        canvas.width = w;
                        canvas.height = h;
                        canvas.getContext('2d').drawImage(img, 0, 0, w, h);
                        URL.revokeObjectURL(url);
                        canvas.toBlob((blob) => {
                            if (!blob) {
                                resolve(file);
                                return;
                            }
                            resolve(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
                        }, 'image/jpeg', 0.78);
                    };
                    img.onerror = () => {
                        URL.revokeObjectURL(url);
                        resolve(file);
                    };
                    img.src = url;
                });

                const setCanonicalFile = (file) => {
                    if (!canonical) return;
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    canonical.files = dt.files;
                };

                const clearCanonicalFile = () => {
                    if (!canonical) return;
                    canonical.value = '';
                };

                block.querySelectorAll('[data-cash-receipt-input]').forEach((input) => {
                    input.addEventListener('change', async () => {
                        const file = input.files?.[0];
                        if (!file) return;
                        block.querySelectorAll('[data-cash-receipt-input]').forEach((el) => {
                            if (el !== input) el.value = '';
                        });
                        const processed = await compressImage(file);
                        setCanonicalFile(processed);
                        filenameEl.textContent = processed.name;
                        preview.classList.remove('d-none');
                        preview.classList.add('d-flex');
                        if (processed.type.startsWith('image/')) {
                            thumb.src = URL.createObjectURL(processed);
                            thumb.classList.remove('d-none');
                        } else {
                            thumb.classList.add('d-none');
                        }
                    });
                });

                removeBtn?.addEventListener('click', () => {
                    block.querySelectorAll('[data-cash-receipt-input]').forEach((el) => { el.value = ''; });
                    clearCanonicalFile();
                    preview.classList.add('d-none');
                    preview.classList.remove('d-flex');
                });

                const typeExpense = document.getElementById('type-expense');
                const syncVisibility = () => {
                    const isExpense = typeExpense?.checked;
                    block.style.display = isExpense ? '' : 'none';
                };
                document.querySelectorAll('input[name="type"]').forEach((el) => el.addEventListener('change', syncVisibility));
                syncVisibility();
            })();
        </script>
    @endpush
@endonce