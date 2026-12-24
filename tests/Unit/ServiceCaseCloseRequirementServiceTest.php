<?php

namespace Tests\Unit;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\RefundStatus;
use App\Enums\ServiceCaseCloseReasonForClosing;
use App\Models\Incident;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\ServiceCaseCloseRequirementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceCaseCloseRequirementServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_inquiry_order_does_not_require_serial_number(): void
    {
        $incident = $this->createIncident(
            orderId: 'INQ-SC08777',
            serialNumber: null,
        );

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertArrayNotHasKey('serial_number', $messages);
        $this->assertSame([], $messages);
    }

    public function test_device_order_requires_serial_number(): void
    {
        $incident = $this->createIncident(
            orderId: 'RD-DEVICE-1',
            serialNumber: null,
        );

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertSame(
            'Serial Number is required before closing this service case.',
            $messages['serial_number'] ?? null,
        );
    }

    public function test_serial_unavailable_exception_still_bypasses_serial_for_device_orders(): void
    {
        $incident = $this->createIncident(
            orderId: 'RD-DEVICE-2',
            serialNumber: null,
        );

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: true,
            referenceNumberUnavailable: false,
        );

        $this->assertArrayNotHasKey('serial_number', $messages);
    }

    public function test_suspicious_serial_blocks_normal_close(): void
    {
        $incident = $this->createIncident(
            orderId: 'RD-DEVICE-3',
            serialNumber: '54SAXXC5514586',
        );

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertSame(
            'Serial number must be verified or corrected before closing this service case.',
            $messages['serial_number'] ?? null,
        );
    }

    public function test_suspicious_serial_close_bypassed_when_serial_unavailable_exception_selected(): void
    {
        $incident = $this->createIncident(
            orderId: 'RD-DEVICE-4',
            serialNumber: '54SAXXC5514586',
        );

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: true,
            referenceNumberUnavailable: false,
        );

        $this->assertArrayNotHasKey('serial_number', $messages);
    }

    public function test_refund_completed_order_does_not_require_serial_or_reference(): void
    {
        $incident = $this->createIncident(
            orderId: 'RD-REFUND-CLOSED-1',
            serialNumber: null,
        );
        $incident->reference_no = '';
        $incident->save();

        RefundRequest::query()->create([
            'order_id' => $incident->order_id,
            'incident_id' => $incident->id,
            'reference_no' => 'REF-CLOSE-REQ-1',
            'amount' => 1200,
            'reason' => 'Refund completed close test.',
            'status' => RefundStatus::Completed,
            'requested_by' => $incident->created_by,
        ]);

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident->fresh(['order.refundRequests']),
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertSame([], $messages);
    }

    public function test_customer_cancelled_close_reason_skips_serial_requirement(): void
    {
        $incident = $this->createIncident(
            orderId: 'RD-CANCEL-CLOSE-1',
            serialNumber: null,
        );

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
            reasonForClosing: ServiceCaseCloseReasonForClosing::CustomerCancelled,
        );

        $this->assertArrayNotHasKey('serial_number', $messages);
        $this->assertArrayNotHasKey('reference_no', $messages);
    }

    public function test_remote_support_order_does_not_require_serial_number(): void
    {
        $incident = $this->createIncident(
            orderId: 'CFPay_techsupport_test_001',
            serialNumber: '10137886',
            cashfreePaymentId: 'cf_pay_remote_support_001',
            deviceModel: null,
            productName: null,
        );

        $this->assertTrue($incident->order?->isRemoteSupportOrder());

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident,
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertSame([], $messages);
    }

    private function createIncident(
        string $orderId,
        ?string $serialNumber,
        ?string $cashfreePaymentId = null,
        ?string $deviceModel = 'MFS 110',
        ?string $productName = 'MFS 110',
    ): Incident {
        $creator = User::factory()->create();

        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => $serialNumber,
            'product_name' => $productName,
            'device_model' => $deviceModel,
            'cashfree_payment_id' => $cashfreePaymentId,
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Close requirement test',
            'description' => 'Close requirement test description.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ])->load('order');
    }
}
