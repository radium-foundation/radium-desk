<?php

namespace Tests\Unit\Shipping;

use App\Services\Shipping\Data\ShiprocketAwbResult;
use App\Services\Shipping\ShiprocketAwbAssignmentRejection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ShiprocketAwbAssignmentRejectionTest extends TestCase
{
    #[Test]
    public function test_courier_not_serviceable_message_is_classified(): void
    {
        $this->assertTrue(ShiprocketAwbAssignmentRejection::isCourierNotServiceable(
            'HTTP 400 — Given courier not serviceable.',
        ));
    }

    #[Test]
    public function test_generic_http_400_is_not_courier_not_serviceable(): void
    {
        $this->assertFalse(ShiprocketAwbAssignmentRejection::isCourierNotServiceable(
            'HTTP 400 — AWB not assigned',
        ));
    }

    #[Test]
    public function test_result_helper_requires_rejected_without_awb(): void
    {
        $result = new ShiprocketAwbResult(
            provider: 'shiprocket',
            status: 'rejected',
            error: 'HTTP 400 — Given courier not serviceable.',
            retryable: false,
        );

        $this->assertTrue($result->isCourierNotServiceableRejection());
    }

    #[Test]
    public function test_retryable_result_is_not_recovery_eligible(): void
    {
        $result = new ShiprocketAwbResult(
            provider: 'shiprocket',
            status: 'failed',
            error: 'timeout',
            retryable: true,
        );

        $this->assertFalse($result->isCourierNotServiceableRejection());
    }

    #[Test]
    public function test_already_assigned_messages_are_classified(): void
    {
        $this->assertTrue(ShiprocketAwbAssignmentRejection::isAlreadyAssigned(
            'AWB is already assigned with routing code - DBR/MHB',
        ));
        $this->assertTrue(ShiprocketAwbAssignmentRejection::isAlreadyAssigned(
            'AWB is already assigned with awb - 284931207584483 and status - PICKUP GENERATED',
        ));
        $this->assertFalse(ShiprocketAwbAssignmentRejection::isAlreadyAssigned(
            'HTTP 400 — Given courier not serviceable.',
        ));
        $this->assertFalse(ShiprocketAwbAssignmentRejection::isAlreadyAssigned(
            'Fake provider rejected AWB assignment.',
        ));
    }

    #[Test]
    public function test_already_assigned_rejection_requires_rejected_without_awb(): void
    {
        $result = new ShiprocketAwbResult(
            provider: 'shiprocket',
            status: 'rejected',
            error: 'AWB is already assigned with routing code - DBR/MHB',
            retryable: false,
        );

        $this->assertTrue($result->isAlreadyAssignedRejection());
        $this->assertTrue(ShiprocketAwbAssignmentRejection::isAlreadyAssignedRejection($result));

        $withAwb = new ShiprocketAwbResult(
            provider: 'shiprocket',
            status: 'rejected',
            awb: '123',
            error: 'AWB is already assigned with routing code - DBR/MHB',
            retryable: false,
        );
        $this->assertFalse($withAwb->isAlreadyAssignedRejection());
    }
}
