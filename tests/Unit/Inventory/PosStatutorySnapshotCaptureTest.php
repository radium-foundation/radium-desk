<?php

namespace Tests\Unit\Inventory;

use App\Services\Inventory\PosStatutorySnapshot;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosStatutorySnapshotCaptureTest extends TestCase
{
    public function test_b2b_missing_place_of_supply_falls_back_to_billing_state(): void
    {
        $snapshot = app(PosStatutorySnapshot::class)->capture(null, [
            'buyer_gstin' => '08AAAAA0000A1Z5',
            'billing_address' => 'MI Road',
            'billing_city' => 'Jaipur',
            'billing_state' => 'Rajasthan',
            'billing_pincode' => '302001',
            'place_of_supply_state' => null,
        ]);

        $this->assertSame('08AAAAA0000A1Z5', $snapshot['buyer_gstin']);
        $this->assertSame('Rajasthan', $snapshot['place_of_supply_state']);
        $this->assertSame('Rajasthan', $snapshot['billing_address_structured']['state'] ?? null);
    }

    public function test_b2b_still_requires_a_place_when_billing_state_is_missing(): void
    {
        try {
            app(PosStatutorySnapshot::class)->capture(null, [
                'buyer_gstin' => '08AAAAA0000A1Z5',
                'billing_city' => 'Jaipur',
                'billing_pincode' => '302001',
                'place_of_supply_state' => null,
            ]);
            $this->fail('A B2B snapshot without billing state or place of supply was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Place of supply is required for B2B sales.',
                $exception->errors()['place_of_supply_state'][0] ?? null,
            );
        }
    }

    public function test_b2b_still_rejects_a_place_of_supply_that_differs_from_billing(): void
    {
        try {
            app(PosStatutorySnapshot::class)->capture(null, [
                'buyer_gstin' => '08AAAAA0000A1Z5',
                'billing_city' => 'Jaipur',
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_state' => 'Gujarat',
            ]);
            $this->fail('A divergent B2B place of supply was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Billing state must match the selected place of supply.',
                $exception->errors()['billing_state'][0] ?? null,
            );
        }
    }

    public function test_b2b_still_requires_the_billing_state_to_match_the_gstin(): void
    {
        try {
            app(PosStatutorySnapshot::class)->capture(null, [
                'buyer_gstin' => '07AAAAA0000A1Z5',
                'billing_city' => 'Jaipur',
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_state' => 'Rajasthan',
            ]);
            $this->fail('A billing state that disagrees with the GSTIN was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Billing state must match the GSTIN registered state.',
                $exception->errors()['billing_state'][0] ?? null,
            );
        }
    }

    public function test_b2c_does_not_copy_billing_state_into_a_missing_place_of_supply(): void
    {
        $snapshot = app(PosStatutorySnapshot::class)->capture(null, [
            'buyer_gstin' => null,
            'billing_state' => 'Rajasthan',
            'place_of_supply_state' => null,
        ]);

        $this->assertNull($snapshot['buyer_gstin']);
        $this->assertNull($snapshot['place_of_supply_state']);
    }
}
