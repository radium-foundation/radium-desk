<?php

namespace App\Support\HardwareFulfilment;

use App\Enums\HardwareAwaitingFulfilmentReason;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\WhatsAppTemplate;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HardwareFulfilment\Data\HardwareAwaitingFulfilmentClassifier;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalClassifier;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentStepper;
use App\Services\HardwareFulfilment\Data\HardwareShipmentReadiness;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseEligibility;
use App\Services\HardwareFulfilment\HardwareShipmentEligibility;
use App\Services\Notifications\NotificationChannelAvailabilityService;
use App\Services\Notifications\NotificationCustomerContactResolver;
use App\Services\Notifications\NotificationMailSender;
use App\Services\ShortLinks\ShortLinkService;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use App\Services\SupportContactResolver;
use App\Support\AppDateFormatter;

/**
 * Read-only Hardware Fulfilment card for Customer 360.
 * Does not ingest, allocate, invoice, or ship.
 */
final class HardwareFulfilmentCustomer360Presenter
{
    public function __construct(
        private readonly HardwareFulfilmentOperationalClassifier $classifier,
        private readonly HardwareShipmentEligibility $eligibility,
        private readonly NotificationCustomerContactResolver $contacts,
        private readonly NotificationMailSender $mailSender,
        private readonly SupportContactResolver $supportContactResolver,
        private readonly NotificationChannelAvailabilityService $channels,
        private readonly HardwareReturnSerialReleaseEligibility $returnSerials,
        private readonly ShortLinkService $shortLinks,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function present(?Order $order, ?User $user, ?Incident $incident = null): ?array
    {
        if ($order === null) {
            return null;
        }

        $sourceId = strtoupper(trim((string) $order->order_id));
        $isHardwareShaped = str_starts_with($sourceId, 'RDE') || str_starts_with($sourceId, 'RIN');
        $fulfilment = HardwareFulfilmentNavigation::resolveForOrder($order);

        if (! $isHardwareShaped && $fulfilment === null) {
            return null;
        }

        $ready = null;
        if ($fulfilment !== null) {
            $fulfilment->loadMissing(['commerceOrder.items', 'supportOrder', 'serials', 'shipment']);
            $ready = $this->eligibility->inspect($fulfilment);
            $row = $this->classifier->fromFulfilment($fulfilment, $ready);
        } else {
            $commerce = CommerceOrder::query()
                ->with('items')
                ->where(function ($query) use ($order): void {
                    $query->where('support_order_id', $order->id)
                        ->orWhere('source_id', $order->order_id);
                })
                ->first();
            $row = str_starts_with($sourceId, 'RIN')
                ? $this->classifier->fromRin($order, $commerce)
                : $this->classifier->fromAwaiting($order, $commerce);
        }

        $canOperate = HardwareFulfilmentAccess::allows($user);
        $canAdminFulfilmentControls = HardwareFulfilmentAccess::allowsCustomer360AdminFulfilmentControls($user);
        $canOpen = $fulfilment !== null
            && $canAdminFulfilmentControls
            && HardwareFulfilmentNavigation::userCanOpen($user, $fulfilment);
        $canDownloadDocuments = $fulfilment !== null
            && $canAdminFulfilmentControls;
        $canReceiveReturn = $fulfilment !== null
            && HardwareReturnSerialReleaseAccess::allows($user)
            && $this->returnSerials->isEligible($fulfilment);

        $shipment = $fulfilment !== null
            ? Shipment::query()->where('hardware_fulfilment_id', $fulfilment->id)->orderByDesc('id')->first()
            : null;

        $journey = $this->journey($order, $row, $ready, $shipment, $fulfilment);

        return [
            'row' => $row,
            'journey' => $journey,
            'ready' => $ready,
            'package' => $this->packageTracking($order, $ready, $shipment, $incident),
            'trackingRefreshUrl' => $incident !== null && $canOperate && filled($ready?->awb)
                ? route('dashboard.service-cases.customer-360.hardware-tracking-refresh', $incident)
                : null,
            'milestones' => HardwareFulfilmentStepper::milestones(),
            'currentIndex' => HardwareFulfilmentStepper::currentIndex($row, $ready),
            'currentCaption' => HardwareFulfilmentStepper::currentCaption($row),
            'activity' => $this->activity($ready),
            'canStart' => false,
            'startBlocker' => $this->startBlocker($row, $order),
            'showUrl' => $canOpen ? $row->fulfilmentUrl() : null,
            'primaryUrl' => $canOperate ? $row->primaryUrl() : $row->customer360Url(),
            'canOperate' => $canOperate,
            'canAdminFulfilmentControls' => $canAdminFulfilmentControls,
            'canDownloadDocuments' => $canDownloadDocuments,
            'canReceiveReturn' => $canReceiveReturn,
            'receiveReturnSerials' => $canReceiveReturn
                ? $this->returnSerials->allocatedSerials($fulfilment)
                : collect(),
            'cancelledPreShipment' => $fulfilment?->state === HardwareFulfilmentState::CancelledPreShipment,
        ];
    }

    /**
     * @return array{steps: list<array<string, mixed>>}
     */
    private function journey(
        Order $order,
        HardwareFulfilmentOperationalRow $row,
        ?HardwareShipmentReadiness $ready,
        ?Shipment $shipment,
        ?HardwareFulfilment $fulfilment,
    ): array {
        return app(HardwareShipmentJourneyPresenter::class)->fromFulfilment(
            $order,
            $row,
            $ready,
            $shipment,
            $fulfilment,
        );
    }

    private function startBlocker(HardwareFulfilmentOperationalRow $row, Order $order): ?string
    {
        if ($row->hasFulfilment) {
            return null;
        }

        if (str_starts_with(strtoupper((string) $order->order_id), 'RIN')) {
            return 'Hardware cannot start yet. Verified RIN → Desk hardware mapping is required.';
        }

        if (HardwareAwaitingFulfilmentClassifier::reason($order, $this->commerceFor($order)) !== HardwareAwaitingFulfilmentReason::ReviewCandidate) {
            return $row->blocker;
        }

        return 'Hardware fulfilment has not started.';
    }

    private function commerceFor(Order $order): ?CommerceOrder
    {
        $matches = CommerceOrder::query()
            ->with('items')
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_id', $order->order_id);
            })
            ->get()
            ->unique('id')
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @return list<array{label: string, done: bool}>
     */
    /**
     * @return array<string, mixed>
     */
    private function packageTracking(
        Order $order,
        ?HardwareShipmentReadiness $ready,
        ?Shipment $shipment,
        ?Incident $incident,
    ): array {
        if ($ready === null || ! filled($ready->awb)) {
            return [
                'visible' => false,
            ];
        }

        $normalized = ShiprocketTrackNormalized::tryFrom(trim((string) ($shipment?->provider_track_normalized ?? $ready->providerTrackNormalized ?? '')));
        $hasScan = filled($shipment?->last_scan_activity);
        $staleHours = (int) config('hardware_shipment_tracking.stale_hours', 48);

        $statusLabel = match (true) {
            $normalized !== null && $normalized !== ShiprocketTrackNormalized::Unknown => $normalized->customerVisibleLabel(),
            filled($shipment?->provider_track_status) => (string) $shipment->provider_track_status,
            $hasScan => 'Tracking update available',
            filled($ready->providerTrackStatus) => (string) $ready->providerTrackStatus,
            filled($shipment?->provider_tracked_at) => 'Awaiting first courier scan',
            default => 'Not tracked yet',
        };

        $trackedAt = $shipment?->provider_tracked_at;
        $stale = $trackedAt !== null
            && $normalized !== ShiprocketTrackNormalized::Delivered
            && $trackedAt->diffInHours(now()) >= $staleHours;
        $neverSynced = $trackedAt === null;

        $trackingUrl = $this->customerTrackingUrl($shipment, (string) $ready->awb);

        $copySummary = $this->copyTrackingSummary($ready, $shipment, $statusLabel, $trackingUrl);
        $email = $this->contacts->resolveEmail($order);
        $maskedEmail = $email !== null
            ? StatutoryInvoiceShareAuditTrail::maskRecipient($email)
            : null;
        $canEmail = $incident !== null
            && $email !== null
            && $this->mailSender->isEnabled();
        $whatsappBaseHref = $this->supportContactResolver->whatsappHref(trim((string) ($order->customer_phone ?? '')));
        $whatsappMessage = $this->whatsappTrackingMessage($copySummary, $trackingUrl);
        $manualWhatsapp = $whatsappBaseHref !== '' && $whatsappMessage !== '';
        $templateShare = $incident !== null
            && (bool) ($this->channels->assessWhatsApp($order, WhatsAppTemplate::OrderTrackingUpdate)['available'] ?? false);
        $whatsappMode = $templateShare ? 'template' : 'manual';
        $canWhatsapp = $templateShare || $manualWhatsapp;
        $whatsappUrl = $manualWhatsapp && ! $templateShare
            ? $whatsappBaseHref.'?text='.rawurlencode($whatsappMessage)
            : null;
        $whatsappPostUrl = $templateShare
            ? route('dashboard.service-cases.customer-360.hardware-tracking.whatsapp', $incident)
            : null;

        return [
            'visible' => true,
            'status_label' => $statusLabel,
            'normalized' => $normalized?->value,
            'courier' => filled($ready->courier) ? (string) $ready->courier : null,
            'awb' => (string) $ready->awb,
            'last_scan_activity' => $shipment?->last_scan_activity,
            'last_scan_location' => $shipment?->last_scan_location,
            'last_scan_at_display' => $shipment?->last_scan_at
                ? AppDateFormatter::format($shipment->last_scan_at, 'd M · H:i')
                : null,
            'edd_display' => $shipment?->provider_edd_at
                ? AppDateFormatter::format($shipment->provider_edd_at, 'd M')
                : null,
            'last_synced_display' => $trackedAt
                ? AppDateFormatter::format($trackedAt, 'd M · H:i')
                : null,
            'stale' => $stale,
            'never_synced' => $neverSynced,
            'tracking_url' => $trackingUrl,
            'copy_summary' => $copySummary,
            'email_url' => $incident !== null && $canEmail
                ? route('dashboard.service-cases.customer-360.hardware-tracking.email', $incident)
                : null,
            'masked_email' => $maskedEmail,
            'can_email' => $canEmail,
            'can_whatsapp' => $canWhatsapp,
            'whatsapp_mode' => $whatsappMode,
            'whatsapp_url' => $whatsappUrl,
            'whatsapp_post_url' => $whatsappPostUrl,
            'masked_phone' => StatutoryInvoiceShareAuditTrail::maskPhone((string) ($order->customer_phone ?? '')),
            'whatsapp_message' => $manualWhatsapp ? $whatsappMessage : null,
        ];
    }

    private function customerTrackingUrl(?Shipment $shipment, string $awb): ?string
    {
        $public = $this->publicTrackingUrl($shipment, $awb);
        if ($public === null) {
            return null;
        }

        return $this->shortLinks->shorten($public, source: 'tracking');
    }

    private function publicTrackingUrl(?Shipment $shipment, string $awb): ?string
    {
        $explicit = trim((string) ($shipment?->tracking_url ?? ''));
        if ($explicit !== '' && str_starts_with(strtolower($explicit), 'https://')) {
            return $explicit;
        }

        $awb = trim($awb);
        if ($awb === '' || $shipment === null || $shipment->isExternal()) {
            return null;
        }

        if (strtolower(trim((string) $shipment->provider)) !== 'shiprocket') {
            return null;
        }

        return 'https://shiprocket.co/tracking/'.rawurlencode($awb);
    }

    private function whatsappTrackingMessage(string $copySummary, ?string $trackingUrl): string
    {
        $parts = array_filter([
            $copySummary !== '' ? $copySummary : null,
            $trackingUrl !== null ? 'Track: '.$trackingUrl : null,
        ]);

        return implode("\n", $parts);
    }

    private function copyTrackingSummary(
        HardwareShipmentReadiness $ready,
        ?Shipment $shipment,
        string $statusLabel,
        ?string $trackingUrl,
    ): string {
        $parts = array_filter([
            filled($ready->courier) ? (string) $ready->courier : null,
            $statusLabel !== 'Not tracked yet' ? $statusLabel : null,
            $shipment?->last_scan_activity && $shipment?->last_scan_at
                ? sprintf(
                    'Last scan: %s%s — %s',
                    $shipment->last_scan_activity,
                    filled($shipment->last_scan_location) ? ' · '.$shipment->last_scan_location : '',
                    AppDateFormatter::format($shipment->last_scan_at, 'd M · H:i'),
                )
                : null,
            $shipment?->provider_edd_at
                ? 'EDD: '.AppDateFormatter::format($shipment->provider_edd_at, 'd M')
                : null,
            filled($ready->awb) ? 'AWB: '.$ready->awb : null,
            $trackingUrl !== null ? 'Track: '.$trackingUrl : null,
        ]);

        return implode(' | ', $parts);
    }

    /**
     * @return list<array{label: string, done: bool}>
     */
    private function activity(?HardwareShipmentReadiness $ready): array
    {
        if ($ready === null) {
            return [];
        }

        return [
            ['label' => 'Shipment created', 'done' => $ready->alreadyCreated],
            ['label' => 'AWB assigned', 'done' => filled($ready->awb)],
            ['label' => 'Label generated', 'done' => $ready->labelUrl !== null],
            ['label' => 'Pickup requested', 'done' => $ready->pickupStatus === 'Requested'],
            ['label' => 'Manifest generated', 'done' => $ready->manifestStatus !== 'Not generated'],
            ['label' => 'Package photo', 'done' => $ready->packagePhotoRecorded()],
        ];
    }
}
