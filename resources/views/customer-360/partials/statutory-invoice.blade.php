<section class="customer-360-section c360-statutory-invoice-section"
         data-customer-360-section="statutory-invoice"
         aria-labelledby="customer-360-statutory-invoice-heading">
    <h3 class="customer-360-section-title" id="customer-360-statutory-invoice-heading">Invoice</h3>
    @if(is_array($buyerGstVerification ?? null) && filled($buyerGstVerification['status_label'] ?? null))
        <p class="small mb-2" data-c360-buyer-gst-verification role="status">
            Buyer GST: {{ $buyerGstVerification['status_label'] }}
            @if(filled($buyerGstVerification['reason'] ?? null))
                · {{ $buyerGstVerification['reason'] }}
            @endif
        </p>
    @endif
    @forelse(($statutoryInvoices ?? []) as $invoice)
        <div class="c360-statutory-invoice-card c360-statutory-invoice-card--compact"
             data-c360-invoice-id="{{ $invoice['id'] }}">
            <p class="c360-invoice-line mb-1">
                <span class="c360-invoice-number">{{ $invoice['invoice_number'] }}</span>
                @if(filled($invoice['issued_at_label'] ?? null))
                    <span class="text-muted">· {{ $invoice['issued_at_label'] }}</span>
                @endif
                <span class="text-muted">· {{ $invoice['status_label'] }}</span>
            </p>
            @if(filled($invoice['service_b2c_note'] ?? null))
                <p class="small text-muted mb-2" role="status">{{ $invoice['service_b2c_note'] }}</p>
            @elseif(is_array($invoice['einvoice'] ?? null) && filled($invoice['einvoice']['irn'] ?? null))
                <p class="small mb-2" role="status">IRN {{ $invoice['einvoice']['irn'] }}</p>
            @endif
            <div class="c360-statutory-invoice-actions d-flex flex-wrap gap-2">
                <a class="btn btn-sm btn-outline-primary c360-stitch-icon-btn"
                   href="{{ $invoice['view_url'] }}"
                   target="_blank"
                   rel="noopener"
                   data-c360-invoice-view
                   aria-label="View">
                    <i class="bi bi-eye c360-stitch-btn-icon" aria-hidden="true"></i>
                    <span class="c360-stitch-btn-label">View</span>
                </a>
                <a class="btn btn-sm btn-outline-secondary c360-stitch-icon-btn"
                   href="{{ $invoice['download_url'] }}"
                   data-c360-invoice-download
                   aria-label="PDF">
                    <i class="bi bi-file-earmark-pdf c360-stitch-btn-icon" aria-hidden="true"></i>
                    <span class="c360-stitch-btn-label">PDF</span>
                </a>
                @if($invoice['can_email'])
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary c360-stitch-icon-btn"
                            data-c360-invoice-share="{{ $invoice['email_url'] }}"
                            data-c360-invoice-channel="email"
                            aria-label="Email">
                        <i class="bi bi-envelope c360-stitch-btn-icon" aria-hidden="true"></i>
                        <span class="c360-stitch-btn-label">Email</span>
                    </button>
                @else
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary c360-stitch-icon-btn"
                            disabled
                            title="{{ $invoice['email_unavailable_reason'] }}"
                            aria-label="Email">
                        <i class="bi bi-envelope c360-stitch-btn-icon" aria-hidden="true"></i>
                        <span class="c360-stitch-btn-label">Email</span>
                    </button>
                @endif
                @if($invoice['can_whatsapp'])
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary c360-stitch-icon-btn"
                            data-c360-invoice-share="{{ $invoice['whatsapp_url'] }}"
                            data-c360-invoice-channel="whatsapp"
                            data-c360-invoice-phone-masked="{{ $invoice['masked_phone'] ?? '' }}"
                            aria-label="WhatsApp">
                        <i class="bi bi-whatsapp c360-stitch-btn-icon" aria-hidden="true"></i>
                        <span class="c360-stitch-btn-label">WhatsApp</span>
                    </button>
                @else
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary c360-stitch-icon-btn"
                            disabled
                            title="{{ $invoice['whatsapp_unavailable_reason'] }}"
                            aria-label="WhatsApp">
                        <i class="bi bi-whatsapp c360-stitch-btn-icon" aria-hidden="true"></i>
                        <span class="c360-stitch-btn-label">WhatsApp</span>
                    </button>
                @endif
            </div>
        </div>
    @empty
        <p class="c360-statutory-invoice-empty mb-0" data-c360-invoice-empty role="status">
            @if(filled($missingInvoiceReason ?? null))
                {{ $missingInvoiceReason }}
            @elseif(is_array($statutoryMintOutbox ?? null))
                {{ $statutoryMintOutbox['empty_summary'] ?? 'No invoice has been generated for this order.' }}
            @else
                No invoice has been generated for this order.
            @endif
        </p>
    @endforelse
</section>