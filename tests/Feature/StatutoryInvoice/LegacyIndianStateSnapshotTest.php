<?php

namespace Tests\Feature\StatutoryInvoice;

use App\Enums\StatutorySupplyKind;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\User;
use App\Services\StatutoryInvoice\RadiumBoxServiceCommerceSnapshotService;
use App\Services\StatutoryInvoice\StatutoryBillingIssuer;
use App\Services\StatutoryInvoice\StatutoryLocationSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LegacyIndianStateSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private RadiumBoxServiceCommerceSnapshotService $snapshots;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'channel_ingest.auto_issue_invoice' => false,
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.test',
            'order_lookup.spokes.radiumbox_com.token' => 'test-radiumbox-spoke-token',
            'order_lookup.spokes.radiumbox_com.accepts' => ['rd', 'rde', 'rb', 'rbp', 'rbx'],
        ]);

        $this->snapshots = app(RadiumBoxServiceCommerceSnapshotService::class);
    }

    public function test_legacy_orissa_snapshot_stores_odisha_for_statutory_billing(): void
    {
        Http::fake([
            'radiumbox.test/api/integrations/v1/rd-orders/RB201' => Http::response(
                $this->lookupPayload('RB201', 'Orissa', '  pondicherry  '),
            ),
        ]);

        $commerce = $this->snapshots->ensureForSupportOrder($this->deskOrder('RB201'));

        $this->assertSame('Odisha', $commerce->billing_state);
        $this->assertSame('Puducherry', $commerce->place_of_supply_state);
        $this->assertSame('Odisha', $commerce->billing_address_structured['state'] ?? null);
        $this->assertSame('Cuttack lane, Orissa', $commerce->billing_address_structured['line1'] ?? null);
        $this->assertSame(
            StatutoryLocationSeries::DELHI_B2C,
            app(StatutoryBillingIssuer::class)->require(
                StatutorySupplyKind::Service,
                null,
                null,
                $commerce->billing_state,
            ),
        );
    }

    public function test_unrecognised_snapshot_state_fails_closed_without_reading_the_address(): void
    {
        Http::fake([
            'radiumbox.test/api/integrations/v1/rd-orders/RB202' => Http::response(
                $this->lookupPayload('RB202', 'Somewhere in Orissa', 'Odisha'),
            ),
        ]);

        try {
            $this->snapshots->ensureForSupportOrder($this->deskOrder('RB202'));
            $this->fail('Expected an unrecognised billing state to fail closed.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'billing_state is missing or not a recognised Indian state.',
                $exception->errors()['service_commerce'][0],
            );
        }

        $this->assertSame(0, CommerceOrder::query()->count());
    }

    private function deskOrder(string $orderId): Order
    {
        $actor = User::factory()->create();

        return Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => '1234567',
            'product_name' => 'Mantra MIS100',
            'payment_amount' => 597,
            'cashfree_payment_id' => '6450000'.$orderId,
            'status' => 'active',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function lookupPayload(string $orderId, ?string $billingState, ?string $placeOfSupply): array
    {
        return [
            'status' => 200,
            'message' => 'OK',
            'data' => [
                'correlation' => ['rdorderid' => $orderId],
                'snapshot' => [
                    'customer_name' => 'Buyer',
                    'email' => 'buyer@example.com',
                    'phone' => '9000000201',
                    'serial_number' => '1234567',
                    'product' => 'Mantra MIS100',
                    'rd_service' => '1 Year Unlimited',
                    'order_date' => '2026-09-12 10:00:00',
                ],
                'rd_order' => ['rdorderid' => $orderId, 'paid_amount' => '597', 'gst_no' => null],
                'service_commerce' => [
                    'rdorderid' => $orderId,
                    'billing_state' => $billingState,
                    'place_of_supply_state' => $placeOfSupply,
                    'billing_address' => 'Cuttack lane, Orissa, 753001',
                    'billing_address_structured' => [
                        'line1' => 'Cuttack lane, Orissa',
                        'city' => 'Cuttack',
                        'state' => $billingState,
                        'pincode' => '753001',
                    ],
                    'gst_no' => null,
                    'taxable_value' => 505.94,
                    'tax_total' => 91.06,
                    'line_total' => 597.0,
                    'gst_percentage' => 18.0,
                    'catalog_hsn_sac' => '998314',
                    'service_description' => 'Information Technology consulting',
                    'ordered_at' => '2026-09-12 10:00:00',
                ],
                'lines' => [],
            ],
        ];
    }
}
