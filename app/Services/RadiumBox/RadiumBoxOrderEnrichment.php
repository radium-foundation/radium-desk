<?php

namespace App\Services\RadiumBox;

use Illuminate\Support\Carbon;

readonly class RadiumBoxOrderEnrichment
{
    /**
     * @param  array<int, mixed>|null  $serviceHistory
     * @param  array<string, mixed>|null  $amcDetails
     */
    public function __construct(
        public ?string $serialNumber = null,
        public ?string $deviceModel = null,
        public ?string $activationYear = null,
        public ?string $warranty = null,
        public ?string $amc = null,
        public ?string $radiumboxPaymentStatus = null,
        public ?string $radiumboxOrderStatus = null,
        public ?string $customerName = null,
        public ?string $customerPhone = null,
        public ?string $customerEmail = null,
        public ?string $gstNumber = null,
        public ?string $invoiceNumber = null,
        public ?string $purchaseYear = null,
        public ?array $serviceHistory = null,
        public ?string $amcStatus = null,
        public ?string $amcYear = null,
        public ?array $amcDetails = null,
        public ?string $legacyOrderStatus = null,
        public ?Carbon $legacyOrderDate = null,
        public ?string $paymentMethod = null,
        public ?string $paymentAmount = null,
        public ?Carbon $invoiceDate = null,
        public ?string $shipmentStatus = null,
        public ?string $awb = null,
        public ?string $productVariant = null,
        public ?string $productSku = null,
        /** @var array<string, mixed>|null */
        public ?array $deliveryAddress = null,
        public ?string $cashfreeOrderId = null,
        public ?string $customerOrderId = null,
    ) {}

    public function withOrderCorrelationIds(?string $cashfreeOrderId, ?string $customerOrderId): self
    {
        return new self(
            serialNumber: $this->serialNumber,
            deviceModel: $this->deviceModel,
            activationYear: $this->activationYear,
            warranty: $this->warranty,
            amc: $this->amc,
            radiumboxPaymentStatus: $this->radiumboxPaymentStatus,
            radiumboxOrderStatus: $this->radiumboxOrderStatus,
            customerName: $this->customerName,
            customerPhone: $this->customerPhone,
            customerEmail: $this->customerEmail,
            gstNumber: $this->gstNumber,
            invoiceNumber: $this->invoiceNumber,
            purchaseYear: $this->purchaseYear,
            serviceHistory: $this->serviceHistory,
            amcStatus: $this->amcStatus,
            amcYear: $this->amcYear,
            amcDetails: $this->amcDetails,
            legacyOrderStatus: $this->legacyOrderStatus,
            legacyOrderDate: $this->legacyOrderDate,
            paymentMethod: $this->paymentMethod,
            paymentAmount: $this->paymentAmount,
            invoiceDate: $this->invoiceDate,
            shipmentStatus: $this->shipmentStatus,
            awb: $this->awb,
            productVariant: $this->productVariant,
            productSku: $this->productSku,
            deliveryAddress: $this->deliveryAddress,
            cashfreeOrderId: $cashfreeOrderId ?? $this->cashfreeOrderId,
            customerOrderId: $customerOrderId ?? $this->customerOrderId,
        );
    }

    public function hasData(): bool
    {
        return filled($this->serialNumber)
            || filled($this->deviceModel)
            || filled($this->activationYear)
            || filled($this->warranty)
            || filled($this->amc);
    }

    public function hasLegacyPreviewData(): bool
    {
        return $this->hasData()
            || filled($this->customerName)
            || filled($this->customerPhone)
            || filled($this->customerEmail)
            || filled($this->gstNumber)
            || filled($this->invoiceNumber)
            || filled($this->purchaseYear)
            || filled($this->serviceHistory)
            || filled($this->amcStatus)
            || filled($this->amcYear)
            || filled($this->amcDetails)
            || filled($this->legacyOrderStatus)
            || filled($this->radiumboxOrderStatus)
            || $this->legacyOrderDate !== null
            || filled($this->paymentMethod)
            || filled($this->paymentAmount)
            || $this->invoiceDate !== null
            || filled($this->shipmentStatus)
            || filled($this->awb)
            || filled($this->productVariant)
            || filled($this->productSku)
            || filled($this->deliveryAddress);
    }

    /**
     * @return array<string, string>
     */
    public function supplementalMetadata(): array
    {
        $metadata = array_filter([
            'activation_year' => $this->activationYear,
            'warranty' => $this->warranty,
            'amc' => $this->amc,
            'radiumbox_payment_status' => $this->radiumboxPaymentStatus,
            'radiumbox_order_status' => $this->radiumboxOrderStatus,
        ], fn (?string $value): bool => filled($value));

        if ($this->hasPendingRadiumBoxPaymentStatus()) {
            $metadata['radiumbox_payment_status_ignored'] = 'true';
        }

        return $metadata;
    }

    public function hasPendingRadiumBoxPaymentStatus(): bool
    {
        foreach ([$this->radiumboxPaymentStatus, $this->radiumboxOrderStatus] as $status) {
            if ($status === null) {
                continue;
            }

            $normalized = strtolower(trim($status));

            if (in_array($normalized, ['pending', 'unpaid', 'payment_pending', 'awaiting_payment'], true)) {
                return true;
            }
        }

        return false;
    }
}
