<?php

namespace App\Services\StatutoryInvoice;

use App\Data\StatutoryInvoice\ServiceStatutoryGstIssuanceDecision;
use App\Enums\CommerceOrderStatus;
use App\Enums\EInvoiceRecordStatus;
use App\Enums\ServiceOrderStatus;
use App\Enums\StatutoryInvoice\ServiceStatutoryInvoiceMintTrigger;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Enums\StatutorySupplyKind;
use App\Models\CommerceOrder;
use App\Models\EInvoiceRecord;
use App\Models\FinanceJournal;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\Order;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceItem;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareCommerceStatutoryInvoiceGuard;
use App\Services\RadiumBox\RadiumBoxStatutoryReceiptPublicationOutboxWriter;
use App\Services\StatutoryInvoice\Data\StatutoryInvoiceLineDraft;
use App\Services\StatutoryInvoice\Data\StatutoryInvoiceMintRequest;
use App\Support\BusinessOrderId;
use App\Support\Finance\GstStateCodes;
use App\Support\Inventory\PosSalePaymentState;
use App\Support\StatutoryInvoice\InvoiceRoundOff;
use App\Support\StatutoryInvoice\StatutoryBillingAddressComposer;
use App\Support\StatutoryInvoice\StatutoryBillingStructured;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class StatutoryInvoiceService
{
    public const ATTEMPTS = 5;

    private ?Carbon $mintCommercialAt = null;

    public function __construct(
        private readonly StatutoryInvoiceNumberingService $numbering,
        private readonly StatutoryInvoiceAccountingPolicy $accounting,
        private readonly StatutoryMintEligibility $eligibility,
        private readonly StatutoryDocumentService $documents,
        private readonly EInvoiceEligibility $einvoiceEligibility,
        private readonly EInvoiceOutboxWriter $einvoiceOutbox,
        private readonly StatutoryBillingIssuer $issuer,
        private readonly StatutorySellerIdentity $seller,
        private readonly StatutoryLocationSeries $locations,
        private readonly GstSplitService $gstSplit,
        private readonly ServiceSacResolver $serviceSac,
        private readonly HardwareCommerceStatutoryInvoiceGuard $hardwareCommerceInvoice,
        private readonly EInvoiceUqcMapper $uqc,
        private readonly ServiceStatutoryClassification $serviceStatutory,
        private readonly PlaceOfSupplyResolver $placeOfSupply,
        private readonly EInvoiceInputReadiness $inputReadiness,
        private readonly RadiumBoxServiceCommerceSnapshotService $radiumBoxServiceCommerce,
        private readonly RdServiceInAst300CommerceSnapshotService $rdServiceInAst300Commerce,
        private readonly StatutoryInvoiceCommerceLinePresentation $commerceLinePresentation,
        private readonly StatutorySupplyKindResolver $supplyKinds,
        private readonly ServiceStatutoryGstB2bClassification $serviceGstClassification,
        private readonly ServiceStatutoryAutoIssuancePolicy $autoIssuancePolicy,
        private readonly RadiumBoxStatutoryReceiptPublicationOutboxWriter $radiumBoxStatutoryReceiptPublicationOutbox,
        private readonly StatutoryBillingAddressComposer $billingAddressComposer,
        private readonly CommerceOrderBillToResolver $commerceBillTo,
        private readonly CommerceBuyerGstMintGate $commerceBuyerGstMintGate,
        private readonly CommerceOrderBuyerGstB2cConversionService $buyerGstB2cConversions,
        private readonly CommerceOrderBuyerGstVerificationService $buyerGstVerification,
        private readonly CommerceStatutoryInvoiceAutoEmailDispatcher $commerceAutoEmail,
    ) {}

    public function findBySource(
        StatutoryInvoiceChannel $channel,
        StatutoryInvoiceSourceType $sourceType,
        string $sourceId,
    ): ?StatutoryInvoice {
        return StatutoryInvoice::query()
            ->where('channel', $channel->value)
            ->where('source_type', $sourceType->value)
            ->where('source_id', $sourceId)
            ->first();
    }

    public function mint(StatutoryInvoiceMintRequest $request, ?User $actor = null): StatutoryInvoice
    {
        $this->accounting->assertJournalsMustNotPost();
        $this->assertLines($request);
        $this->assertInternalReceiptIsNotReused($request);

        $existing = $this->findBySource($request->channel, $request->sourceType, $request->sourceId);
        if ($existing !== null) {
            return $existing->load(['items', 'allocation']);
        }

        $request = $this->applyServiceGstSplit($request);
        $request = $this->applyPlaceOfSupplySnapshot($request);
        $request = $this->applyBillingAddressSnapshot($request);
        $this->assertB2bInputReadinessForMint($request);

        try {
            return DB::transaction(function () use ($request, $actor): StatutoryInvoice {
                $again = $this->findBySource($request->channel, $request->sourceType, $request->sourceId);
                if ($again !== null) {
                    return $again->load(['items', 'allocation']);
                }

                $request = $this->applyServiceGstSplit($request);
                $request = $this->applyPlaceOfSupplySnapshot($request);
                $request = $this->applyBillingAddressSnapshot($request);
                $this->assertB2bInputReadinessForMint($request);

                $allocation = $this->numbering->allocate(
                    $request->idempotencyKey(),
                    $actor,
                    $request->numberingLocation,
                    $this->financialYear($request),
                );

                if ($request->internalReceiptNumber !== null
                    && $allocation->allocated_number === $request->internalReceiptNumber) {
                    throw ValidationException::withMessages([
                        'invoice_number' => 'The internal POS receipt number cannot be used as the statutory invoice number.',
                    ]);
                }

                $totals = $this->totals($request);
                $this->assertIntraStateMintTotals($request, $totals);
                $documentType = StatutoryInvoiceDocumentType::tryFrom((string) config('statutory_invoices.document_type', 'tax_invoice'))
                    ?? StatutoryInvoiceDocumentType::TaxInvoice;

                $seller = $this->sellerForRequest($request);

                $invoice = StatutoryInvoice::query()->create([
                    'invoice_number' => $allocation->allocated_number,
                    'sequence_allocation_id' => $allocation->id,
                    'document_type' => $documentType,
                    'status' => StatutoryInvoiceStatus::Issued,
                    'channel' => $request->channel,
                    'source_type' => $request->sourceType->value,
                    'source_id' => $request->sourceId,
                    'source_order_id' => $request->sourceOrderId,
                    'idempotency_key' => $request->idempotencyKey(),
                    'inventory_sale_id' => $request->inventorySaleId,
                    'support_order_id' => $request->supportOrderId,
                    'branch_id' => $request->branchId,
                    'seller_gstin' => $seller['gstin'],
                    'seller_name' => $seller['name'],
                    'buyer_name' => $request->buyerName,
                    'buyer_phone' => $request->buyerPhone,
                    'buyer_gstin' => $request->buyerGstin,
                    'billing_address' => $request->billingAddress,
                    'billing_address_structured' => $request->billingAddressStructured,
                    'place_of_supply_state' => $request->placeOfSupplyState,
                    'place_of_supply_state_code' => $request->placeOfSupplyStateCode,
                    'place_of_supply_source' => $request->placeOfSupplySource,
                    'taxable_value' => $totals['taxable_value'],
                    'shipping_amount' => round(max(0, $request->shippingAmount), 2),
                    'discount' => $request->discount,
                    'tax_total' => $totals['tax_total'],
                    'cgst' => $totals['cgst'],
                    'sgst' => $totals['sgst'],
                    'igst' => $totals['igst'],
                    'rounding' => $totals['rounding'],
                    'invoice_value' => $totals['invoice_value'],
                    'payment_method' => $request->paymentMethod,
                    'payment_reference' => $request->paymentReference,
                    'finance_journal_id' => null,
                    'issued_by' => $actor?->id,
                    'issued_at' => now(),
                ]);

                foreach ($request->lines as $index => $line) {
                    StatutoryInvoiceItem::query()->create([
                        'invoice_id' => $invoice->id,
                        'line_no' => $index + 1,
                        'sku' => $line->sku,
                        'description' => $line->description,
                        'hsn_sac' => $line->hsnSac,
                        'uqc' => $line->uqc,
                        'qty' => $line->qty,
                        'unit_price' => $line->unitPrice,
                        'discount' => $line->discount,
                        'gst_percentage' => $line->gstPercentage,
                        'taxable_value' => $line->taxableValue,
                        'tax_total' => $line->taxTotal,
                        'cgst' => $line->cgst,
                        'sgst' => $line->sgst,
                        'igst' => $line->igst,
                        'line_total' => $line->lineTotal,
                    ]);
                }

                if ($allocation->invoice_id === null) {
                    $allocation->update(['invoice_id' => $invoice->id]);
                }

                if ($request->inventorySaleId !== null && Schema::hasTable('inventory_sales')) {
                    DB::table('inventory_sales')
                        ->where('id', $request->inventorySaleId)
                        ->whereNull('statutory_invoice_id')
                        ->update(['statutory_invoice_id' => $invoice->id]);
                }

                $this->assertNoFinanceJournal($invoice);

                return $invoice->load(['items', 'allocation']);
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findBySource($request->channel, $request->sourceType, $request->sourceId);
            if ($existing !== null) {
                return $existing->load(['items', 'allocation']);
            }

            throw $exception;
        }
    }

    public function issueFromPosSale(InventorySale $sale, ?User $actor = null): StatutoryInvoice
    {
        return DB::transaction(function () use ($sale, $actor): StatutoryInvoice {
            $sale = InventorySale::query()->lockForUpdate()->findOrFail($sale->id);

            return $this->issueFromPosSaleWhileSaleLocked($sale, $actor);
        });
    }

    private function issueFromPosSaleWhileSaleLocked(InventorySale $sale, ?User $actor = null): StatutoryInvoice
    {
        if ($sale->statutory_invoice_id !== null) {
            $existing = StatutoryInvoice::query()->find($sale->statutory_invoice_id);
            if ($existing === null) {
                throw ValidationException::withMessages([
                    'sale' => 'The POS sale already links a statutory invoice that could not be loaded. No new invoice number was allocated.',
                ]);
            }

            $this->generateDocumentSafely($existing);
            $this->queueEinvoiceIfEligible($existing);

            return $existing->load(['items', 'allocation', 'document']);
        }

        $this->eligibility->assertSaleCanMint($sale);
        $sale->loadMissing(['lines.product', 'lines.variant', 'customer', 'branch']);

        $lines = [];
        foreach ($sale->lines as $line) {
            $qty = (int) $line->qty;
            $unit = (float) $line->unit_price;
            $discount = (float) $line->discount;
            $taxable = round(($unit * $qty) - $discount, 2);

            $lines[] = new StatutoryInvoiceLineDraft(
                description: $line->catalogLabel(),
                qty: $qty,
                unitPrice: $unit,
                gstPercentage: (float) $line->gst_percentage,
                taxTotal: (float) $line->tax,
                lineTotal: (float) $line->line_total,
                taxableValue: $taxable,
                discount: $discount,
                sku: $line->variant?->sku ?? $line->product?->sku,
                hsnSac: $line->product?->hsn_code,
                uqc: $this->resolveLineUqc(
                    StatutoryInvoiceChannel::DeskPos->value,
                    $line->variant?->sku ?? $line->product?->sku,
                    $line->catalogLabel(),
                    $line->product?->hsn_code,
                    null,
                    $line->uqc,
                    $line->product?->uqc,
                ),
            );
        }

        $headerDiscount = round((float) $sale->discount - $sale->lines->sum(fn ($line) => (float) $line->discount), 2);
        if ($headerDiscount < 0) {
            $headerDiscount = 0.0;
        }

        $invoice = $this->mint(new StatutoryInvoiceMintRequest(
            channel: StatutoryInvoiceChannel::DeskPos,
            sourceType: StatutoryInvoiceSourceType::InventorySale,
            sourceId: (string) $sale->id,
            lines: $lines,
            sourceOrderId: $sale->sale_no,
            inventorySaleId: $sale->id,
            branchId: $sale->branch_id,
            sellerGstin: null,
            sellerName: null,
            buyerName: $sale->buyerNameForStatutory(),
            buyerPhone: $sale->customer?->phone,
            buyerGstin: BuyerGstin::normalize($sale->buyer_gstin),
            billingAddress: $sale->billing_address,
            placeOfSupplyState: $sale->place_of_supply_state,
            discount: $headerDiscount,
            paymentMethod: PosSalePaymentState::isPaymentPending($sale) ? null : $sale->payment_method,
            paymentReference: PosSalePaymentState::isPaymentPending($sale) ? null : $sale->payment_reference,
            internalReceiptNumber: $sale->invoice_number,
            numberingLocation: $this->issuer->requireForProductBranch($sale->branch?->code),
            financialYearToken: $sale->completed_at !== null
                ? StatutoryFinancialYear::containing($sale->completed_at)->token()
                : null,
            billingAddressStructured: StatutoryBillingStructured::fromStored($sale->billing_address_structured),
            shippingAmount: round(max(0, (float) ($sale->shipping_amount ?? 0)), 2),
        ), $actor);

        $this->generateDocumentSafely($invoice);
        $this->queueEinvoiceIfEligible($invoice);

        return $invoice->load(['items', 'allocation', 'document']);
    }

    public function issueFromCommerceOrder(CommerceOrder $order, ?User $actor = null): StatutoryInvoice
    {
        $existing = $this->findBySource(
            $order->channel,
            StatutoryInvoiceSourceType::CommerceOrder,
            $order->source_id,
        );
        if ($existing !== null) {
            $this->linkCommerceOrder($order, $existing);
            $this->generateDocumentSafely($existing);
            $this->queueEinvoiceIfEligible($existing);
            $this->commerceAutoEmail->dispatchIfEligible($existing);

            return $existing->load(['items', 'allocation', 'document']);
        }

        if ($this->hardwareCommerceInvoice->requiresHardwareSerialPath($order)) {
            $order->loadMissing(['items', 'hardwareFulfilment']);
            $this->commerceBuyerGstMintGate->assertNotBlocking($order);

            return $this->hardwareCommerceInvoice->issue($order, $actor);
        }

        $this->eligibility->assertOrderCanMint($order);

        $order->loadMissing('items');
        $commercialAt = $this->eligibility->commercialDate($order);
        $catalogUqc = $this->catalogUqcByProductId($order->items->pluck('product_id')->all());
        $lines = [];
        $resolvedHsns = [];
        foreach ($order->items as $line) {
            if (! $this->commerceLinePresentation->includesOnStatutoryInvoice($line)) {
                continue;
            }

            $hsnSac = $this->serviceSac->forCommerceItem($order, $line);
            $resolvedHsns[] = $hsnSac;
            $productUqc = $line->product_id !== null
                ? ($catalogUqc[$line->product_id] ?? null)
                : null;
            $lines[] = new StatutoryInvoiceLineDraft(
                description: $this->commerceLinePresentation->invoiceDescription($line, $commercialAt),
                qty: (int) $line->qty,
                unitPrice: (float) $line->unit_price,
                gstPercentage: (float) $line->gst_percentage,
                taxTotal: (float) $line->tax_total,
                lineTotal: (float) $line->line_total,
                taxableValue: (float) $line->taxable_value,
                discount: (float) ($line->discount ?? 0),
                sku: $line->sku,
                hsnSac: $hsnSac,
                uqc: $this->resolveLineUqc(
                    $order->channel->value,
                    $line->sku,
                    $line->description,
                    $hsnSac,
                    $line->amcid !== null ? (int) $line->amcid : null,
                    $line->uqc,
                    $productUqc,
                    $line->shipping_line_kind,
                ),
            );
        }

        if ($lines === []) {
            throw ValidationException::withMessages([
                'commerce_order' => StatutoryInvoiceCommerceBillableLines::NO_BILLABLE_LINES,
            ]);
        }

        $this->mintCommercialAt = $this->eligibility->commercialDate($order);
        $gstDecision = $this->serviceGstIssuanceDecision($order, $resolvedHsns);
        if ($gstDecision->requiresGstReview) {
            throw ValidationException::withMessages([
                'commerce_order' => $gstDecision->reviewNote() ?? 'Buyer GST details require GST review.',
            ]);
        }

        $buyerGstinForMint = $gstDecision->buyerGstinForMint;
        $billTo = $this->commerceBillTo->resolveForMint($order);

        try {
            $invoice = $this->mint(new StatutoryInvoiceMintRequest(
                channel: $order->channel,
                sourceType: StatutoryInvoiceSourceType::CommerceOrder,
                sourceId: $order->source_id,
                lines: $lines,
                sourceOrderId: $order->source_order_id ?? $order->source_id,
                sellerGstin: null,
                sellerName: null,
                buyerName: $order->customer_name,
                buyerPhone: $order->customer_phone,
                buyerGstin: $buyerGstinForMint,
                billingAddress: $billTo['flat'],
                placeOfSupplyState: $order->place_of_supply_state,
                discount: (float) ($order->discount ?? 0),
                paymentMethod: $order->payment_method,
                paymentReference: $order->payment_reference,
                supportOrderId: $this->resolveSupportOrderId($order),
                numberingLocation: $this->issuer->requireForCommerceOrder(
                    $order->branch_code,
                    $buyerGstinForMint,
                    $order->billing_state,
                    $resolvedHsns,
                ),
                financialYearToken: $this->mintCommercialAt !== null
                    ? StatutoryFinancialYear::containing($this->mintCommercialAt)->token()
                    : null,
                radiumboxServicePublishSellingGst: $order->channel === StatutoryInvoiceChannel::RadiumBoxCom
                    && BusinessOrderId::isRadiumBoxService($order->source_id),
                billingAddressStructured: StatutoryBillingStructured::fromStored($billTo['structured']),
            ), $actor);
        } finally {
            $this->mintCommercialAt = null;
        }

        $this->linkCommerceOrder($order, $invoice);
        $this->buyerGstB2cConversions->attachIssuedStatutoryInvoice($order, $invoice);
        $this->generateDocumentSafely($invoice);
        $this->queueEinvoiceIfEligible($invoice);
        $this->commerceAutoEmail->dispatchIfEligible($invoice);

        return $invoice->load(['items', 'allocation', 'document']);
    }

    /**
     * Issue the statutory invoice for a Desk support order by delegating to
     * the existing commerce-order identity (rdservice.in for RD*, radiumbox.com
     * for RB* service). Does not mint a second support_order numbering identity.
     */
    public function issueFromSupportOrder(
        Order $order,
        ?User $actor = null,
        ?ServiceStatutoryInvoiceMintTrigger $automaticMintTrigger = null,
    ): StatutoryInvoice {
        $effectiveTrigger = $automaticMintTrigger ?? ServiceStatutoryInvoiceMintTrigger::InvoiceRetry;
        $this->autoIssuancePolicy->assertAutomaticIssuanceAllowed($order, $effectiveTrigger);

        if (BusinessOrderId::isRadiumBoxService($order->order_id)) {
            $this->radiumBoxServiceCommerce->ensureForSupportOrder($order);
        }

        $commerce = $this->commerceOrderForSupportOrder($order);

        if ($commerce->support_order_id === null) {
            $commerce->forceFill(['support_order_id' => $order->id])->save();
        } elseif ((int) $commerce->support_order_id !== (int) $order->id) {
            throw ValidationException::withMessages([
                'support_order' => 'The commerce order is already linked to a different Desk order.',
            ]);
        }

        $commerce = $this->rdServiceInAst300Commerce->repairSupportOnlyCommerceIfNeeded(
            $commerce->fresh(['items']) ?? $commerce,
            $order,
        );

        return $this->issueFromCommerceOrder($commerce->fresh(['items']) ?? $commerce, $actor);
    }

    public function issueFromServiceOrder(ServiceOrder $order, ?User $actor = null): StatutoryInvoice
    {
        if ($order->statutory_invoice_id !== null) {
            $existing = StatutoryInvoice::query()->find($order->statutory_invoice_id);
            if ($existing === null) {
                throw ValidationException::withMessages([
                    'service_order' => 'The service order already links a statutory invoice that could not be loaded.',
                ]);
            }

            $this->generateDocumentSafely($existing);
            $this->queueEinvoiceIfEligible($existing);

            return $existing->load(['items', 'allocation', 'document']);
        }

        $existing = $this->findBySource(
            StatutoryInvoiceChannel::DeskService,
            StatutoryInvoiceSourceType::ServiceOrder,
            $order->order_number,
        );
        if ($existing !== null) {
            $this->linkServiceOrder($order->fresh() ?? $order, $existing);
            $this->generateDocumentSafely($existing);
            $this->queueEinvoiceIfEligible($existing);

            return $existing->load(['items', 'allocation', 'document']);
        }

        return DB::transaction(function () use ($order, $actor): StatutoryInvoice {
            $order = ServiceOrder::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status === ServiceOrderStatus::Cancelled) {
                throw ValidationException::withMessages([
                    'service_order' => 'Cancelled service orders cannot be invoiced.',
                ]);
            }

            if ($order->statutory_invoice_id !== null) {
                $existing = StatutoryInvoice::query()->findOrFail($order->statutory_invoice_id);

                return $existing->load(['items', 'allocation', 'document']);
            }

            $again = $this->findBySource(
                StatutoryInvoiceChannel::DeskService,
                StatutoryInvoiceSourceType::ServiceOrder,
                $order->order_number,
            );
            if ($again !== null) {
                $this->linkServiceOrder($order, $again);

                return $again->load(['items', 'allocation', 'document']);
            }

            $order->loadMissing(['lines.serviceItem', 'customer', 'branch']);
            if ($order->lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'service_order' => 'Service order has no lines.',
                ]);
            }

            $lines = [];
            $resolvedSacs = [];
            foreach ($order->lines as $line) {
                $resolvedSacs[] = $line->sac_code;
                $serviceSku = $line->serviceItem?->code;
                $profile = $this->serviceStatutory->profileForCommerceLine(
                    StatutoryInvoiceChannel::DeskService->value,
                    $serviceSku,
                    (string) $line->description,
                    $line->sac_code,
                );
                $lines[] = new StatutoryInvoiceLineDraft(
                    description: (string) $line->description,
                    qty: (int) $line->qty,
                    unitPrice: (float) $line->unit_price_ex_gst,
                    gstPercentage: (float) $line->gst_rate,
                    taxTotal: (float) $line->tax_total,
                    lineTotal: (float) $line->line_total,
                    taxableValue: (float) $line->taxable_value,
                    discount: (float) $line->discount,
                    sku: $serviceSku,
                    hsnSac: $line->sac_code,
                    uqc: $profile !== null
                        ? $this->uqc->snapshot(null, $profile->uqc)
                        : null,
                );
            }

            $headerDiscount = round((float) $order->discount - $order->lines->sum(fn ($line) => (float) $line->discount), 2);
            if ($headerDiscount < 0) {
                $headerDiscount = 0.0;
            }

            $invoice = $this->mint(new StatutoryInvoiceMintRequest(
                channel: StatutoryInvoiceChannel::DeskService,
                sourceType: StatutoryInvoiceSourceType::ServiceOrder,
                sourceId: $order->order_number,
                lines: $lines,
                sourceOrderId: $order->order_number,
                branchId: $order->branch_id,
                sellerGstin: null,
                sellerName: null,
                buyerName: $order->buyer_name,
                buyerPhone: $order->buyer_phone,
                buyerGstin: BuyerGstin::normalize($order->buyer_gstin),
                billingAddress: $order->billing_address,
                placeOfSupplyState: $order->place_of_supply_state,
                discount: $headerDiscount,
                paymentMethod: null,
                paymentReference: $order->payment_reference,
                numberingLocation: $this->issuer->requireForServicePosBranch($order->branch?->code),
                financialYearToken: StatutoryFinancialYear::containing(now())->token(),
                billingAddressStructured: StatutoryBillingStructured::fromStored($order->billing_address_structured),
            ), $actor);

            $this->linkServiceOrder($order, $invoice);
            $this->generateDocumentSafely($invoice);
            $this->queueEinvoiceIfEligible($invoice);

            return $invoice->load(['items', 'allocation', 'document']);
        }, self::ATTEMPTS);
    }

    /**
     * Owner-initiated re-evaluation for invoices whose e-invoice record was
     * skipped after issuance. Does not mutate posted invoice fields and does
     * not bypass EInvoiceIrnGuard when an IRN already exists.
     */
    public function reevaluateEinvoiceEligibility(StatutoryInvoice $invoice): void
    {
        $existing = EInvoiceRecord::query()->where('invoice_id', $invoice->id)->first();
        if (EInvoiceIrnGuard::recordHasIssuedIrn($existing) || EInvoiceIrnGuard::mustNotResubmit($existing)) {
            return;
        }
        if (EInvoiceIrnGuard::mustRecoverInsteadOfGenerate($existing)) {
            return;
        }
        if ($existing !== null && $existing->status !== EInvoiceRecordStatus::Skipped->value) {
            return;
        }

        $decision = $this->einvoiceEligibility->evaluate($invoice);
        $attributes = EInvoiceIrnGuard::attributesWithoutClearingIssuedIrn([
            'provider' => (string) config('statutory_invoices.einvoice.provider', 'none'),
            'status' => $decision->eligible
                ? EInvoiceRecordStatus::Queued->value
                : EInvoiceRecordStatus::Skipped->value,
            'response_payload' => $decision->eligible
                ? ['queue_reason' => $decision->reason, 'reevaluated_at' => now()->toIso8601String()]
                : ['skip_reason' => $decision->reason, 'reevaluated_at' => now()->toIso8601String()],
        ]);

        EInvoiceRecord::query()->updateOrCreate(
            ['invoice_id' => $invoice->id],
            $attributes,
        );

        if ($decision->eligible) {
            $this->einvoiceOutbox->write($invoice);
        }
    }

    public function cancel(StatutoryInvoice $invoice, User $actor, string $reason): StatutoryInvoice
    {
        if ($invoice->status === StatutoryInvoiceStatus::Cancelled) {
            return $invoice;
        }

        $invoice->update([
            'status' => StatutoryInvoiceStatus::Cancelled,
            'cancelled_by' => $actor->id,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
        ]);

        return $invoice->fresh() ?? $invoice;
    }

    private function commerceOrderForSupportOrder(Order $order): CommerceOrder
    {
        $sourceId = trim((string) $order->order_id);
        if ($sourceId === '') {
            throw ValidationException::withMessages([
                'support_order' => 'Desk order is missing an order id.',
            ]);
        }

        $channel = $this->serviceCommerceChannelForSupportOrderId($sourceId);

        $commerce = CommerceOrder::query()
            ->where('channel', $channel)
            ->where('source_type', StatutoryInvoiceSourceType::CommerceOrder->value)
            ->where('source_id', $sourceId)
            ->first();

        if ($commerce === null) {
            throw ValidationException::withMessages([
                'support_order' => match ($channel) {
                    StatutoryInvoiceChannel::RadiumBoxCom => 'No radiumbox.com service commerce order is linked to this Desk order.',
                    StatutoryInvoiceChannel::RdServiceNet => 'No rdservice.net commerce order is linked to this Desk order.',
                    default => 'No rdservice.in commerce order is linked to this Desk order.',
                },
            ]);
        }

        return $commerce;
    }

    private function serviceCommerceChannelForSupportOrderId(string $sourceId): StatutoryInvoiceChannel
    {
        if (BusinessOrderId::isRadiumBoxService($sourceId)) {
            return StatutoryInvoiceChannel::RadiumBoxCom;
        }

        $parsed = BusinessOrderId::parse($sourceId);
        if ($parsed !== null
            && $parsed['owner'] === 'rdservice.net'
            && $parsed['kind'] === 'service') {
            return StatutoryInvoiceChannel::RdServiceNet;
        }

        return StatutoryInvoiceChannel::RdServiceIn;
    }

    private function resolveSupportOrderId(CommerceOrder $order): ?int
    {
        if ($order->support_order_id !== null) {
            return (int) $order->support_order_id;
        }

        if ($order->channel !== StatutoryInvoiceChannel::RdServiceIn
            && $order->channel !== StatutoryInvoiceChannel::RadiumBoxCom) {
            return null;
        }

        $deskId = Order::query()
            ->where('order_id', $order->source_id)
            ->value('id');

        return $deskId !== null ? (int) $deskId : null;
    }

    /**
     * @param  list<mixed>  $productIds
     * @return array<int, string|null>
     */
    private function catalogUqcByProductId(array $productIds): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            $int = (int) $id;
            if ($int > 0) {
                $ids[$int] = $int;
            }
        }
        if ($ids === []) {
            return [];
        }

        return InventoryProduct::query()->whereIn('id', array_values($ids))->pluck('uqc', 'id')->all();
    }

    private function linkCommerceOrder(CommerceOrder $order, StatutoryInvoice $invoice): void
    {
        if ($order->statutory_invoice_id === null) {
            $order->statutory_invoice_id = $invoice->id;
        }
        if ($order->status !== CommerceOrderStatus::Invoiced) {
            $order->status = CommerceOrderStatus::Invoiced;
        }
        if ($order->support_order_id === null && $invoice->support_order_id !== null) {
            $order->support_order_id = $invoice->support_order_id;
        }
        $order->save();
    }

    private function linkServiceOrder(ServiceOrder $order, StatutoryInvoice $invoice): void
    {
        $order->forceFill([
            'statutory_invoice_id' => $invoice->id,
            'status' => ServiceOrderStatus::Invoiced,
            'invoiced_at' => $order->invoiced_at ?? now(),
        ])->save();
    }

    private function generateDocumentSafely(StatutoryInvoice $invoice): void
    {
        try {
            $this->documents->generate($invoice);
        } catch (\Throwable) {
            // Number stays allocated. Document GET can regenerate.
        }
    }

    public function queueEinvoiceIfEligible(StatutoryInvoice $invoice): void
    {
        $existing = EInvoiceRecord::query()->where('invoice_id', $invoice->id)->first();
        if (EInvoiceIrnGuard::recordHasIssuedIrn($existing) || EInvoiceIrnGuard::mustNotResubmit($existing)) {
            return;
        }
        if (EInvoiceIrnGuard::mustRecoverInsteadOfGenerate($existing)) {
            return;
        }
        if ($existing !== null && $existing->status === EInvoiceRecordStatus::Skipped->value) {
            return;
        }

        $decision = $this->einvoiceEligibility->evaluate($invoice);
        $attributes = EInvoiceIrnGuard::attributesWithoutClearingIssuedIrn([
            'provider' => (string) config('statutory_invoices.einvoice.provider', 'none'),
            'status' => $decision->eligible
                ? EInvoiceRecordStatus::Queued->value
                : EInvoiceRecordStatus::Skipped->value,
            'response_payload' => $decision->eligible
                ? ['queue_reason' => $decision->reason]
                : ['skip_reason' => $decision->reason],
        ]);

        EInvoiceRecord::query()->updateOrCreate(
            ['invoice_id' => $invoice->id],
            $attributes,
        );

        if ($decision->eligible) {
            $this->einvoiceOutbox->write($invoice);
        }

        $this->radiumBoxStatutoryReceiptPublicationOutbox->enqueue($invoice->fresh() ?? $invoice);
    }

    private function applyServiceGstSplit(StatutoryInvoiceMintRequest $request): StatutoryInvoiceMintRequest
    {
        if (! in_array($request->sourceType, [
            StatutoryInvoiceSourceType::CommerceOrder,
            StatutoryInvoiceSourceType::ServiceOrder,
            StatutoryInvoiceSourceType::InventorySale,
        ], true)) {
            return $request;
        }

        $location = is_string($request->numberingLocation) ? trim($request->numberingLocation) : '';
        if ($location === '') {
            throw ValidationException::withMessages([
                'gst' => GstSplitService::SELLER_STATE_UNSET,
            ]);
        }

        $sellerCode = $this->locations->gstStateCode($location);
        $place = $request->placeOfSupplyState;
        $tolerance = PublishSellingExclusiveGstTolerance::forMintRequest($request, $this->mintCommercialAt);
        $placeCode = GstStateCodes::codeForName(is_string($place) ? trim($place) : '');
        $intraState = $placeCode !== null && trim($sellerCode) === $placeCode;

        if ($intraState) {
            $splitInputs = [];
            foreach ($request->lines as $line) {
                $splitInputs[] = [
                    'taxableValue' => $line->taxableValue,
                    'taxTotal' => $line->taxTotal,
                    'gstPercentage' => $line->gstPercentage,
                ];
            }

            $components = $this->gstSplit->splitIntraStateLines(
                $sellerCode,
                $place,
                $splitInputs,
                $tolerance,
            );

            $lines = [];
            foreach ($request->lines as $index => $line) {
                [$cgst, $sgst, $igst] = $components[$index];
                $lines[] = $line->withTaxComponents($cgst, $sgst, $igst);
            }

            return $request->withLines($lines);
        }

        $lines = [];
        foreach ($request->lines as $line) {
            $split = $this->gstSplit->splitLine(
                $sellerCode,
                $place,
                $line->gstPercentage,
                $line->taxableValue,
                $line->taxTotal,
                $tolerance,
            );
            $lines[] = $line->withTaxComponents($split->cgst, $split->sgst, $split->igst);
        }

        return $request->withLines($lines);
    }

    private function financialYear(StatutoryInvoiceMintRequest $request): ?StatutoryFinancialYear
    {
        if ($request->numberingLocation === null) {
            return null;
        }

        if ($request->financialYearToken !== null && trim($request->financialYearToken) !== '') {
            return StatutoryFinancialYear::fromToken($request->financialYearToken);
        }

        return StatutoryFinancialYear::containing(now());
    }

    /**
     * @return array{gstin: ?string, name: ?string}
     */
    private function sellerForRequest(StatutoryInvoiceMintRequest $request): array
    {
        if ($request->numberingLocation !== null && trim($request->numberingLocation) !== '') {
            $profile = $this->seller->requireForLocation($request->numberingLocation);
            $supplied = BuyerGstin::normalize($request->sellerGstin);
            if ($supplied !== null && $supplied !== $profile->gstin) {
                throw ValidationException::withMessages([
                    'seller' => 'Payload seller GSTIN cannot override the billing-issuer GSTIN.',
                ]);
            }

            return [
                'gstin' => $profile->gstin,
                'name' => $profile->legalName,
            ];
        }

        return [
            'gstin' => $request->sellerGstin,
            'name' => $request->sellerName,
        ];
    }

    /**
     * @return array{taxable_value: float, tax_total: float, invoice_value: float, cgst: ?float, sgst: ?float, igst: ?float}
     */
    private function totals(StatutoryInvoiceMintRequest $request): array
    {
        $taxable = 0.0;
        $tax = 0.0;
        $lineTotal = 0.0;
        $cgstPaise = 0;
        $sgstPaise = 0;
        $igstPaise = 0;
        $hasCgst = false;
        $hasSgst = false;
        $hasIgst = false;

        $maxLineGstRate = 0.0;
        foreach ($request->lines as $line) {
            $taxable += $line->taxableValue;
            $tax += $line->taxTotal;
            $lineTotal += $line->lineTotal;
            $maxLineGstRate = max($maxLineGstRate, (float) $line->gstPercentage);
            if ($line->cgst !== null) {
                $cgstPaise += IntraStateCgstSgstRules::moneyPaise((float) $line->cgst);
                $hasCgst = true;
            }
            if ($line->sgst !== null) {
                $sgstPaise += IntraStateCgstSgstRules::moneyPaise((float) $line->sgst);
                $hasSgst = true;
            }
            if ($line->igst !== null) {
                $igstPaise += IntraStateCgstSgstRules::moneyPaise((float) $line->igst);
                $hasIgst = true;
            }
        }

        $shippingAmount = round(max(0, $request->shippingAmount), 2);
        if ($shippingAmount > 0) {
            $shippingTax = round($shippingAmount * ($maxLineGstRate / 100), 2);
            $tax += $shippingTax;
            $lineTotal += $shippingAmount + $shippingTax;

            $location = is_string($request->numberingLocation) ? trim($request->numberingLocation) : '';
            if ($location !== '' && ($hasCgst || $hasSgst || $hasIgst)) {
                $sellerCode = $this->locations->gstStateCode($location);
                $place = $request->placeOfSupplyState;
                $placeCode = GstStateCodes::codeForName(is_string($place) ? trim($place) : '');
                $intraState = $placeCode !== null && trim($sellerCode) === $placeCode;

                if ($intraState) {
                    $totalTaxPaise = IntraStateCgstSgstRules::moneyPaise(round($tax, 2));
                    $targetHeaderHalf = IntraStateCgstSgstRules::headerHalfFromTotalTaxPaise($totalTaxPaise);
                    $shippingHalfPaise = $targetHeaderHalf - $cgstPaise;
                    if ($shippingHalfPaise < 0) {
                        throw ValidationException::withMessages([
                            'gst' => GstSplitService::COMPONENTS_MISMATCH,
                        ]);
                    }
                    $cgstPaise += $shippingHalfPaise;
                    $sgstPaise += $shippingHalfPaise;
                    $hasCgst = true;
                    $hasSgst = true;
                } else {
                    $split = $this->gstSplit->splitLine(
                        $sellerCode,
                        $place,
                        $maxLineGstRate,
                        $shippingAmount,
                        $shippingTax,
                        PublishSellingExclusiveGstTolerance::forMintRequest($request, $this->mintCommercialAt),
                    );
                    if ($split->cgst > 0) {
                        $cgstPaise += IntraStateCgstSgstRules::moneyPaise($split->cgst);
                        $hasCgst = true;
                    }
                    if ($split->sgst > 0) {
                        $sgstPaise += IntraStateCgstSgstRules::moneyPaise($split->sgst);
                        $hasSgst = true;
                    }
                    if ($split->igst > 0) {
                        $igstPaise += IntraStateCgstSgstRules::moneyPaise($split->igst);
                        $hasIgst = true;
                    }
                }
            }
        }

        $unrounded = round($lineTotal - $request->discount, 2);
        $roundOff = InvoiceRoundOff::nearestRupee($unrounded);

        return [
            'taxable_value' => round($taxable, 2),
            'tax_total' => round($tax, 2),
            'rounding' => $roundOff['rounding'],
            'invoice_value' => $roundOff['rounded'],
            'cgst' => $hasCgst ? IntraStateCgstSgstRules::fromPaise($cgstPaise) : null,
            'sgst' => $hasSgst ? IntraStateCgstSgstRules::fromPaise($sgstPaise) : null,
            'igst' => $hasIgst ? IntraStateCgstSgstRules::fromPaise($igstPaise) : null,
        ];
    }

    private function assertLines(StatutoryInvoiceMintRequest $request): void
    {
        if ($request->lines === []) {
            throw ValidationException::withMessages([
                'lines' => 'A statutory invoice requires at least one line.',
            ]);
        }

        if ($request->sourceId === '') {
            throw ValidationException::withMessages([
                'source_id' => 'A statutory invoice requires a source id.',
            ]);
        }
    }

    private function assertInternalReceiptIsNotReused(StatutoryInvoiceMintRequest $request): void
    {
        if ($request->internalReceiptNumber === null || $request->internalReceiptNumber === '') {
            return;
        }

        $conflict = StatutoryInvoice::query()
            ->where('invoice_number', $request->internalReceiptNumber)
            ->first();
        if ($conflict !== null) {
            throw ValidationException::withMessages([
                'invoice_number' => 'The internal POS receipt number cannot be used as the statutory invoice number.',
            ]);
        }
    }

    private function applyPlaceOfSupplySnapshot(StatutoryInvoiceMintRequest $request): StatutoryInvoiceMintRequest
    {
        $pos = $this->placeOfSupply->resolveForMint($request);
        if (! $pos->isResolvable()) {
            return $request;
        }

        return $request->withPlaceOfSupplySnapshot($pos->state, $pos->stateCode, $pos->source);
    }

    private function applyBillingAddressSnapshot(StatutoryInvoiceMintRequest $request): StatutoryInvoiceMintRequest
    {
        $composed = $this->billingAddressComposer->compose(
            $request->billingAddress,
            $request->billingAddressStructured,
        );

        return $request->withBillingAddress($composed['flat'], $composed['structured']);
    }

    /**
     * @param  list<string|null>  $resolvedHsns
     */
    private function serviceGstIssuanceDecision(CommerceOrder $order, array $resolvedHsns): ServiceStatutoryGstIssuanceDecision
    {
        $authorizedB2c = $this->buyerGstB2cConversions->approvedConversion($order);
        if ($authorizedB2c !== null) {
            return new ServiceStatutoryGstIssuanceDecision(
                issueAsB2b: false,
                buyerGstinForMint: null,
                b2cDowngradeCode: 'gstin_verification_b2c_conversion',
                statutoryIssuanceNote: $authorizedB2c->invoice_remark,
            );
        }

        if ($this->buyerGstVerification->isEnabled()) {
            return $this->serviceGstClassification->resolveForServiceOrder($order);
        }

        if ($this->supplyKinds->requireFromLines($resolvedHsns) !== StatutorySupplyKind::Service) {
            return new ServiceStatutoryGstIssuanceDecision(
                issueAsB2b: BuyerGstin::isValid(BuyerGstin::normalize($order->buyer_gstin)),
                buyerGstinForMint: BuyerGstin::normalize($order->buyer_gstin),
                b2cDowngradeCode: null,
            );
        }

        return $this->serviceGstClassification->resolveForServiceOrder($order);
    }

    private function assertB2bInputReadinessForMint(StatutoryInvoiceMintRequest $request): void
    {
        $buyerGstin = BuyerGstin::normalize($request->buyerGstin);
        if ($buyerGstin === null || ! BuyerGstin::isValid($buyerGstin)) {
            return;
        }

        $blocked = $this->commerceBuyerGstMintGate->blockingReasonsForMintRequest($request);
        $pos = $this->placeOfSupply->resolveForMint($request);
        if (! $pos->isResolvable()) {
            $blocked[] = 'place_of_supply_unresolved';
        }

        if (! config('statutory_invoices.buyer_gstin_verification.enabled', false)) {
            $structured = StatutoryBillingStructured::fromStored($request->billingAddressStructured);
            $billingStateCode = $structured !== null
                ? GstStateCodes::codeForName((string) ($structured['state'] ?? ''))
                : null;
            $gstinStateCode = BuyerGstin::stateCode($buyerGstin);
            if ($gstinStateCode !== null
                && $billingStateCode !== null
                && $gstinStateCode !== $billingStateCode) {
                $blocked[] = 'buyer_pin_gstin_state_mismatch';
            }
        }

        foreach ($request->lines as $line) {
            $profile = $this->serviceStatutory->profileForCommerceLine(
                $request->channel->value,
                $line->sku,
                $line->description,
                $line->hsnSac,
            );
            if ($profile === null) {
                continue;
            }
            $resolvedUqc = $this->resolveLineUqc(
                $request->channel->value,
                $line->sku,
                $line->description,
                $line->hsnSac,
                null,
                $line->uqc,
                $profile->uqc,
            );
            $uqc = $this->uqc->resolve($resolvedUqc);
            if ($uqc['gap'] !== null) {
                $blocked[] = $uqc['gap'];
            }
        }

        $blocked = array_values(array_unique($blocked));
        if ($blocked === []) {
            return;
        }

        throw ValidationException::withMessages([
            'einvoice_readiness' => 'Statutory invoice input is not IRN-ready: '.implode(', ', $blocked),
        ]);
    }

    private function resolveLineUqc(
        ?string $channel,
        ?string $sku,
        ?string $description,
        ?string $hsnSac,
        ?int $amcId,
        ?string $lineUqc,
        ?string $catalogUqc,
        ?string $shippingLineKind = null,
    ): ?string {
        $profile = $this->serviceStatutory->profileForCommerceLine(
            $channel,
            $sku,
            $description,
            $hsnSac,
            $amcId,
            $shippingLineKind,
        );
        if ($profile !== null) {
            return $this->uqc->snapshot($lineUqc, $profile->uqc);
        }

        return $this->uqc->snapshot($lineUqc, $catalogUqc ?? $this->catalogUqcForSku($sku));
    }

    private function catalogUqcForSku(?string $sku): ?string
    {
        $sku = is_string($sku) ? trim($sku) : '';
        if ($sku === '') {
            return null;
        }

        $sku = \App\Support\Inventory\InventorySkuAlias::canonical($sku);
        $uqc = InventoryProduct::query()->where('sku', $sku)->value('uqc');

        return is_string($uqc) && trim($uqc) !== '' ? $uqc : null;
    }

    /**
     * @param  array{tax_total: float, cgst: ?float, sgst: ?float, igst: ?float}  $totals
     */
    private function assertIntraStateMintTotals(StatutoryInvoiceMintRequest $request, array $totals): void
    {
        $headerCgst = $totals['cgst'];
        $headerSgst = $totals['sgst'];
        $headerIgst = $totals['igst'] ?? 0.0;

        if (! IntraStateCgstSgstRules::isIntraStateLine(
            $headerCgst !== null ? (float) $headerCgst : null,
            $headerSgst !== null ? (float) $headerSgst : null,
            $headerIgst !== null ? (float) $headerIgst : null,
        )) {
            return;
        }

        $lineHalves = [];
        foreach ($request->lines as $line) {
            if ($line->cgst === null) {
                continue;
            }
            $lineHalves[] = IntraStateCgstSgstRules::moneyPaise((float) $line->cgst);
        }

        $totalTaxPaise = IntraStateCgstSgstRules::moneyPaise((float) $totals['tax_total']);
        $headerCgstPaise = IntraStateCgstSgstRules::moneyPaise((float) $headerCgst);
        $headerSgstPaise = IntraStateCgstSgstRules::moneyPaise((float) $headerSgst);
        $lineCgstSum = array_sum($lineHalves);
        $shippingAmount = round(max(0, $request->shippingAmount), 2);

        if ($headerCgstPaise !== $headerSgstPaise) {
            throw ValidationException::withMessages([
                'gst' => IntraStateCgstSgstRules::INTRA_STATE_CGST_SGST_UNEQUAL,
            ]);
        }

        $allowedDrift = IntraStateCgstSgstRules::maxInvoiceComponentDriftPaise($totalTaxPaise);
        if (abs($headerCgstPaise + $headerSgstPaise - $totalTaxPaise) > $allowedDrift) {
            throw ValidationException::withMessages([
                'gst' => IntraStateCgstSgstRules::GST_COMPONENTS_MISMATCH,
            ]);
        }

        if ($shippingAmount > 0) {
            $targetHeaderHalf = IntraStateCgstSgstRules::headerHalfFromTotalTaxPaise($totalTaxPaise);
            if ($headerCgstPaise !== $targetHeaderHalf || $headerSgstPaise !== $targetHeaderHalf) {
                throw ValidationException::withMessages([
                    'gst' => IntraStateCgstSgstRules::LINE_HEADER_GST_MISMATCH,
                ]);
            }
            if ($headerCgstPaise < $lineCgstSum) {
                throw ValidationException::withMessages([
                    'gst' => IntraStateCgstSgstRules::LINE_HEADER_GST_MISMATCH,
                ]);
            }

            return;
        }

        IntraStateCgstSgstRules::assertMintSnapshot($totalTaxPaise, $lineHalves);

        if ($headerCgstPaise !== $lineCgstSum) {
            throw ValidationException::withMessages([
                'gst' => IntraStateCgstSgstRules::LINE_HEADER_GST_MISMATCH,
            ]);
        }
    }

    private function assertNoFinanceJournal(StatutoryInvoice $invoice): void
    {
        if ($invoice->finance_journal_id !== null) {
            throw ValidationException::withMessages([
                'finance' => 'Statutory invoices must not post a finance journal in this foundation.',
            ]);
        }

        $count = FinanceJournal::query()
            ->where('source_type', 'statutory_invoice')
            ->where('source_id', $invoice->id)
            ->count();
        if ($count > 0) {
            throw ValidationException::withMessages([
                'finance' => 'Statutory invoices must not post a finance journal in this foundation.',
            ]);
        }
    }
}
