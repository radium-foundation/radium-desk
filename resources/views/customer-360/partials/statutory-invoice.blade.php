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
            <p class="mb-1">
                <strong>{{ $invoice['invoice_number'] }}</strong>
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
                <a class="btn btn-sm btn-outline-primary"
                   href="{{ $invoice['view_url'] }}"
                   target="_blank"
                   rel="noopener"
                   data-c360-invoice-view>
                    View
                </a>
                <a class="btn btn-sm btn-outline-secondary"
                   href="{{ $invoice['download_url'] }}"
                   data-c360-invoice-download>
                    PDF
                </a>
                @if($invoice['can_email'])
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary"
                            data-c360-invoice-share="{{ $invoice['email_url'] }}"
                            data-c360-invoice-channel="email">
                        Email
                    </button>
                @else
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary"
                            disabled
                            title="{{ $invoice['email_unavailable_reason'] }}">
                        Email
                    </button>
                @endif
                @if($invoice['can_whatsapp'])
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary"
                            data-c360-invoice-share="{{ $invoice['whatsapp_url'] }}"
                            data-c360-invoice-channel="whatsapp"
                            data-c360-invoice-phone-masked="{{ $invoice['masked_phone'] ?? '' }}">
                        WhatsApp
                    </button>
                @else
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary"
                            disabled
                            title="{{ $invoice['whatsapp_unavailable_reason'] }}">
                        WhatsApp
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