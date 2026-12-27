@php($presentation = $statutoryPresentation ?? null)
@if(is_array($presentation))
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            @if($presentation['minted'] ?? false)
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="d-flex flex-wrap align-items-baseline gap-2">
                        <span class="pos-section-title mb-0">
                            <i class="bi bi-file-earmark-pdf text-danger me-1" aria-hidden="true"></i>GST tax invoice
                        </span>
                        <span class="text-muted small">Statutory invoice:</span>
                        <span class="fw-semibold font-monospace">{{ $presentation['invoice_number'] }}</span>
                        @if(filled($presentation['issued_at_label'] ?? null))
                            <span class="text-muted small">{{ $presentation['issued_at_label'] }}</span>
                        @endif
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        <a class="btn btn-sm btn-outline-primary" href="{{ $presentation['view_url'] }}" target="_blank" rel="noopener" title="View PDF">
                            <i class="bi bi-eye me-1" aria-hidden="true"></i>View PDF
                        </a>
                        <a class="btn btn-sm btn-outline-secondary" href="{{ $presentation['download_url'] }}" title="Download PDF">
                            <i class="bi bi-download me-1" aria-hidden="true"></i>Download PDF
                        </a>
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary"
                                data-pos-invoice-share
                                data-share-url="{{ $presentation['share_url'] }}"
                                data-share-title="{{ $presentation['share_title'] }}"
                                title="Share">
                            <i class="bi bi-share me-1" aria-hidden="true"></i>Share
                        </button>
                        @if($presentation['can_email'] ?? false)
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary"
                                    data-pos-invoice-email
                                    data-email-url="{{ $presentation['email_url'] }}"
                                    data-customer-email="{{ $presentation['customer_email'] ?? '' }}"
                                    title="Email">
                                <i class="bi bi-envelope me-1" aria-hidden="true"></i>Email
                            </button>
                        @else
                            <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="{{ $presentation['email_unavailable_reason'] ?? 'Email unavailable' }}">
                                <i class="bi bi-envelope me-1" aria-hidden="true"></i>Email
                            </button>
                        @endif
                        @if(filled($presentation['finance_show_url'] ?? null))
                            <a href="{{ $presentation['finance_show_url'] }}" class="btn btn-sm btn-outline-secondary" title="View Invoice">
                                <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View Invoice
                            </a>
                        @endif
                    </div>
                </div>
                @if(is_array($presentation['einvoice'] ?? null))
                    @php($einvoice = $presentation['einvoice'])
                    @php($tone = $einvoice['tone'] ?? 'info')
                    @php($toneClass = in_array($tone, ['success', 'warning', 'danger'], true) ? $tone : 'info')
                    @php($toneIcon = match ($toneClass) {
                        'success' => 'bi-patch-check-fill',
                        'warning' => 'bi-exclamation-triangle-fill',
                        'danger' => 'bi-x-octagon-fill',
                        default => 'bi-info-circle-fill',
                    })
                    <div class="pos-einvoice-strip pos-einvoice-strip--{{ $toneClass }}">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="badge text-bg-{{ $toneClass === 'info' ? 'secondary' : $toneClass }}">
                                <i class="bi {{ $toneIcon }} me-1" aria-hidden="true"></i>{{ $einvoice['status_label'] }}
                            </span>
                            @if(filled($einvoice['irn'] ?? null))
                                <span class="d-inline-flex align-items-center gap-1">
                                    <span class="font-monospace">IRN: {{ $einvoice['irn'] }}</span>
                                    <button type="button"
                                            class="btn btn-sm btn-outline-secondary pos-icon-btn"
                                            data-copy-irn="{{ $einvoice['irn'] }}"
                                            title="Copy IRN"
                                            aria-label="Copy IRN">
                                        <i class="bi bi-clipboard" aria-hidden="true"></i>
                                    </button>
                                </span>
                            @endif
                            @if(filled($einvoice['ack_no'] ?? null))
                                <span>Ack No: {{ $einvoice['ack_no'] }}</span>
                            @endif
                            @if(filled($einvoice['ack_date'] ?? null))
                                <span>Ack Date: {{ $einvoice['ack_date'] }}</span>
                            @endif
                        </div>
                        @if(filled($einvoice['why'] ?? null))
                            <div class="mt-1">{{ $einvoice['why'] }}</div>
                        @endif
                        @if(filled($einvoice['next_action'] ?? null))
                            <div>{{ $einvoice['next_action'] }}</div>
                        @endif
                    </div>
                @endif
            @else
                <h2 class="pos-section-title mb-2">
                    <i class="bi bi-file-earmark-pdf text-danger me-1" aria-hidden="true"></i>GST tax invoice
                </h2>
                <p class="mb-2 text-muted">{{ $presentation['eligibility_summary'] ?? 'GST invoice was not issued for this sale.' }}</p>
                @if(!empty($presentation['eligibility_errors']))
                    <ul class="small text-muted mb-2">
                        @foreach($presentation['eligibility_errors'] as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
                @if($presentation['can_issue_from_finance'] ?? false)
                    <form method="POST" action="{{ $presentation['issue_url'] }}" data-once-submit>
                        @csrf
                        <button class="btn btn-sm btn-outline-primary">Issue from Finance Hub</button>
                    </form>
                @endif
            @endif
        </div>
    </div>
@endif
