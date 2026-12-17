@php
    $order = $incident->order;
    $customerNameValue = old('customer_name', $customerName);
    $customerPhoneValue = old('customer_phone', $customerPhone);
    $customerEmailValue = old('customer_email', $customerEmail);
    $reasonValue = old('reason');
    $hasCommerceOrder = (bool) ($hasCommerceOrder ?? false);
    $buyerGstin = $buyerGstin ?? null;
    $buyerGstinInvalid = (bool) ($buyerGstinInvalid ?? false);
    $canEditBuyerGstin = (bool) ($canEditBuyerGstin ?? false);
    $buyerGstinLockedReason = $buyerGstinLockedReason ?? null;
    $focusBuyerGstin = (bool) ($focusBuyerGstin ?? false);
    $hardwareProductSummary = $hardwareProductSummary ?? null;
    $hardwareAllocatedSerials = $hardwareAllocatedSerials ?? [];
    $buyerGstinValue = old('buyer_gstin', $buyerGstin);
@endphp

<form method="POST"
      action="{{ $workspaceActionUrl }}"
      data-workspace-action-form="correct-customer-details"
      data-correct-customer-details-dialog
      data-c360-dialog
      data-c360-success-title="Customer details updated"
      data-c360-success-items="Updated Successfully|Audit Recorded|History Saved|Customer360 Refreshed"
      data-original-customer-name="{{ $customerName }}"
      data-original-customer-phone="{{ $customerPhone }}"
      data-original-customer-email="{{ $customerEmail }}"
      data-original-buyer-gstin="{{ $buyerGstin }}"
      @if($focusBuyerGstin) data-focus="gstin" @endif
      class="workspace-note-dialog c360-dialog c360-correction-dialog correct-customer-details-dialog">
    @csrf
    @method('PATCH')
    <input type="hidden" name="workspace_context" value="{{ $workspaceContext }}">

    <x-c360.dialog-header
        icon="👤"
        title="Correct Customer Details"
        subtitle="Safely update customer information while preserving complete history." />

    <div class="modal-body workspace-note-dialog-body c360-dialog-body pt-2">
        @if($errors->any())
            <div class="alert alert-danger py-2 px-3 small mb-3" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <x-c360.dialog-body-layout>
            <x-slot:sidebar>
                <x-c360.correction-dialog-sidebar
                    :order="$order"
                    :incident="$incident"
                    :workspace-context="$workspaceContext"
                    :can-correct-serial-number="$canCorrectSerialNumber ?? false"
                    :hardware-product-summary="$hardwareProductSummary"
                    :hardware-allocated-serials="$hardwareAllocatedSerials" />
            </x-slot:sidebar>

            <div data-correct-customer-details-step="edit" class="c360-dialog-step">
                <x-c360.section-card
                    title="Customer details"
                    heading-id="correct-customer-details-fields-heading"
                    class="mb-2">
                    <div class="c360-dialog-form-grid">
                        <div class="c360-dialog-field">
                            <label for="correct-customer-name" class="form-label">Customer Name</label>
                            <input type="text"
                                   id="correct-customer-name"
                                   name="customer_name"
                                   class="form-control @error('customer_name') is-invalid @enderror"
                                   value="{{ $customerNameValue }}"
                                   maxlength="255"
                                   autocomplete="name"
                                   data-c360-change-field>
                            @error('customer_name')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="c360-dialog-field">
                            <label for="correct-customer-phone" class="form-label">Mobile Number</label>
                            <input type="text"
                                   id="correct-customer-phone"
                                   name="customer_phone"
                                   class="form-control @error('customer_phone') is-invalid @enderror"
                                   value="{{ $customerPhoneValue }}"
                                   maxlength="50"
                                   autocomplete="tel"
                                   data-c360-change-field>
                            @error('customer_phone')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="c360-dialog-field c360-dialog-field--full">
                            <label for="correct-customer-email" class="form-label">Email Address</label>
                            <input type="email"
                                   id="correct-customer-email"
                                   name="customer_email"
                                   class="form-control @error('customer_email') is-invalid @enderror"
                                   value="{{ $customerEmailValue }}"
                                   maxlength="255"
                                   autocomplete="email"
                                   data-c360-change-field>
                            @error('customer_email')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        </div>

                        @if($hasCommerceOrder)
                            <div class="c360-dialog-field c360-dialog-field--full">
                                <label for="correct-customer-gstin" class="form-label">Customer GSTIN (B2B)</label>
                                @if($canEditBuyerGstin)
                                    @if($buyerGstinInvalid)
                                        <div class="mb-1">
                                            <span class="badge text-bg-danger">Current GSTIN is invalid — fix or clear to B2C before invoicing</span>
                                        </div>
                                    @endif
                                    <input type="text"
                                           id="correct-customer-gstin"
                                           name="buyer_gstin"
                                           class="form-control font-monospace @error('buyer_gstin') is-invalid @enderror"
                                           value="{{ $buyerGstinValue }}"
                                           maxlength="15"
                                           placeholder="15-character GSTIN (leave blank for B2C)"
                                           autocomplete="off"
                                           autocapitalize="characters"
                                           spellcheck="false"
                                           data-c360-change-field
                                           data-buyer-gstin-input>
                                    <p class="small mb-0 mt-1" data-buyer-gstin-status aria-live="polite"></p>
                                    @error('buyer_gstin')
                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                    @enderror
                                    @if(filled($buyerGstin))
                                        <div class="form-check mt-2 mb-0">
                                            <input class="form-check-input"
                                                   type="checkbox"
                                                   id="correct-customer-clear-gstin"
                                                   name="clear_buyer_gstin"
                                                   value="1"
                                                   data-buyer-gstin-clear
                                                   @checked(old('clear_buyer_gstin'))>
                                            <label class="form-check-label small" for="correct-customer-clear-gstin">
                                                Clear GSTIN (Treat as B2C)
                                            </label>
                                        </div>
                                    @endif
                                @else
                                    <div class="form-control bg-light font-monospace" readonly>
                                        {{ filled($buyerGstin) ? $buyerGstin : 'B2C (No GSTIN)' }}
                                    </div>
                                    <p class="small text-muted mb-0 mt-1">{{ $buyerGstinLockedReason ?: 'Locked — GST invoice already issued.' }}</p>
                                @endif
                            </div>
                        @endif
                    </div>

                    <x-c360.change-status class="mt-2 mb-0" unchanged-text="No changes" />
                </x-c360.section-card>

                <x-c360.section-card
                    title="Correction reason"
                    heading-id="correct-customer-details-reason-heading"
                    class="mb-2">
                    <x-c360.reason-field
                        id="correct-customer-reason"
                        name="reason"
                        label="Why are these details being corrected?"
                        :value="$reasonValue"
                        compact
                        show-counter />
                </x-c360.section-card>

                <x-c360.section-card
                    title="Verification source"
                    heading-id="correct-customer-verification-heading"
                    class="mb-0">
                    <x-c360.verification-source />
                </x-c360.section-card>
            </div>

            <div class="d-none c360-dialog-step"
                 data-correct-customer-details-step="review"
                 aria-live="polite">
                <x-c360.section-card title="Review" heading-id="correct-customer-details-review-heading">
                    <div class="alert alert-warning py-2 px-3 small d-none mb-3"
                         role="alert"
                         data-correct-customer-details-no-changes>
                        No customer fields were changed.
                    </div>

                    <div class="c360-dialog-review-list"
                         data-correct-customer-details-review-list></div>

                    <section class="c360-dialog-review-card c360-dialog-review-reason-card d-none"
                             data-correct-customer-details-review-reason
                             aria-labelledby="correct-customer-details-review-reason-heading">
                        <h4 class="c360-dialog-review-card-title"
                            id="correct-customer-details-review-reason-heading">
                            Reason
                        </h4>
                        <p class="c360-dialog-review-reason-text mb-0"
                           data-correct-customer-details-review-reason-text></p>
                    </section>

                    <section class="c360-dialog-review-card c360-dialog-review-source-card d-none"
                             data-correct-customer-details-review-source
                             aria-labelledby="correct-customer-details-review-source-heading">
                        <h4 class="c360-dialog-review-card-title"
                            id="correct-customer-details-review-source-heading">
                            Verification source
                        </h4>
                        <p class="c360-dialog-review-source-text mb-0"
                           data-correct-customer-details-review-source-text></p>
                    </section>
                </x-c360.section-card>

                <x-c360.impact-checklist
                    class="mt-3"
                    :items="[
                        'Customer360',
                        'Search',
                        'Timeline',
                        'Audit',
                        'Future WhatsApp',
                        'Future Email',
                    ]" />
            </div>
        </x-c360.dialog-body-layout>
    </div>

    <x-c360.modal-footer>
        <button type="button" class="btn c360-dialog-btn-ghost" data-bs-dismiss="modal">Cancel</button>
        <button type="button"
                class="btn c360-dialog-btn-ghost d-none"
                data-correct-customer-details-back>
            Back
        </button>
        <button type="button"
                class="btn c360-dialog-btn-primary"
                data-correct-customer-details-review
                disabled>
            Review Changes
        </button>
        <button type="submit"
                class="btn c360-dialog-btn-primary d-none"
                data-correct-customer-details-confirm>
            Confirm Changes
        </button>
    </x-c360.modal-footer>
</form>
