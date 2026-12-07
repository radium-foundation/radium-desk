<?php

namespace Tests\Feature\ChannelIngest;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutorySupplyKind;
use App\Models\CommerceOrder;
use App\Services\ChannelIngest\ChannelIngestAuthenticator;
use App\Services\StatutoryInvoice\StatutoryBillingIssuer;
use App\Services\StatutoryInvoice\StatutoryLocationSeries;
use App\Support\Finance\GstStateCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyIndianStateIngestTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-rdservice-in-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'channel_ingest.secrets.rdservice_in' => self::SECRET,
            'channel_ingest.auto_issue_invoice' => false,
            'channel_ingest.cutover_approved' => false,
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
        ]);
    }

    #[DataProvider('legacyStates')]
    public function test_legacy_state_is_stored_canonically_and_statutory_billing_accepts_it(
        string $supplied,
        string $canonical,
    ): void {
        $payload = $this->payload('RD-'.substr(sha1($supplied), 0, 10));
        $payload['billing_address'] = [
            'line1' => '12 Harbour Road',
            'city' => 'Testville',
            'state' => $supplied,
            'pincode' => '110001',
        ];
        $payload['shipping_address'] = [
            'line1' => '9 Delivery Lane',
            'city' => 'Testville',
            'state' => $supplied,
            'pincode' => '110001',
        ];
        $payload['place_of_supply_state'] = $supplied;

        $this->signedPost($payload)->assertCreated();

        $order = CommerceOrder::query()->firstOrFail();
        $this->assertSame($canonical, $order->billing_state);
        $this->assertSame($canonical, $order->place_of_supply_state);
        $this->assertSame($canonical, $order->billing_address_structured['state'] ?? null);
        $this->assertSame($canonical, $order->shipping_address_structured['state'] ?? null);
        $this->assertSame('12 Harbour Road', $order->billing_address_structured['line1'] ?? null);
        $this->assertNotNull(GstStateCodes::codeForName($order->billing_state));
        $this->assertNotNull(GstStateCodes::codeForName($order->shipping_address_structured['state'] ?? null));

        $issuer = app(StatutoryBillingIssuer::class);
        $this->assertSame(
            StatutoryLocationSeries::DELHI_B2C,
            $issuer->require(StatutorySupplyKind::Service, null, null, $order->billing_state),
        );
        $this->assertSame(
            StatutoryLocationSeries::DELHI_B2C,
            $issuer->require(StatutorySupplyKind::Service, null, null, $supplied),
        );
    }

    public function test_lowercase_official_state_is_stored_as_the_registry_name(): void
    {
        $payload = $this->payload('RD-CASE');
        $payload['billing_address'] = [
            'line1' => '12 Street',
            'city' => 'Pune',
            'state' => '  maharashtra  ',
            'pincode' => '411001',
        ];
        $payload['place_of_supply_state'] = 'MAHARASHTRA';

        $this->signedPost($payload)->assertCreated();

        $order = CommerceOrder::query()->firstOrFail();
        $this->assertSame('Maharashtra', $order->billing_state);
        $this->assertSame('Maharashtra', $order->place_of_supply_state);
        $this->assertSame(
            StatutoryLocationSeries::MUMBAI,
            app(StatutoryBillingIssuer::class)->require(
                StatutorySupplyKind::Service,
                null,
                null,
                $order->billing_state,
            ),
        );
    }

    public function test_blank_or_unrecognised_state_fails_closed_and_address_text_is_not_parsed(): void
    {
        foreach (['', '   ', 'Narnia', 'Somewhere in Orissa', '27', 'MH'] as $invalid) {
            $payload = $this->payload('RD-BAD-'.substr(sha1($invalid), 0, 8));
            $payload['billing_address'] = [
                'line1' => '12 Harbour Road, Orissa',
                'city' => 'Cuttack',
                'state' => $invalid,
                'pincode' => '753001',
            ];

            $this->signedPost($payload)->assertStatus(422);
        }

        $shipping = $this->payload('RD-BAD-SHIP');
        $shipping['billing_address'] = [
            'line1' => '12 Street',
            'state' => 'Odisha',
        ];
        $shipping['shipping_address'] = [
            'line1' => '9 Lane, Pondicherry',
            'state' => 'Fantasy Land',
        ];
        $this->signedPost($shipping)->assertStatus(422);

        $place = $this->payload('RD-BAD-POS');
        $place['place_of_supply_state'] = '   ';
        $this->signedPost($place)->assertStatus(422);

        $this->assertSame(0, CommerceOrder::query()->count());

        $flat = $this->payload('RD-FLAT');
        $flat['billing_address'] = '12 Harbour Road, Cuttack, Orissa, 753001';
        $flat['shipping_address'] = '9 Lane, Pondicherry';

        $this->signedPost($flat)->assertCreated();

        $order = CommerceOrder::query()->firstOrFail();
        $this->assertNull($order->billing_state);
        $this->assertSame('12 Harbour Road, Cuttack, Orissa, 753001', $order->billing_address);
        $this->assertSame('9 Lane, Pondicherry', $order->shipping_address);
        $this->assertNull($order->shipping_address_structured);
        $this->assertSame('Delhi', $order->place_of_supply_state);
    }

    public function test_statutory_issuer_rejects_unrecognised_billing_state(): void
    {
        $this->expectException(ValidationException::class);

        app(StatutoryBillingIssuer::class)->require(
            StatutorySupplyKind::Service,
            null,
            null,
            'Somewhere in Orissa',
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function legacyStates(): array
    {
        $merged = 'Dadra and Nagar Haveli and Daman and Diu';

        return [
            'daman and diu' => ['Daman and Diu', $merged],
            'daman ampersand' => ['  Daman & Diu  ', $merged],
            'dadra' => ['Dadra & Nagar Haveli', $merged],
            'merged' => ['Dadra & Nagar Haveli and Daman & Diu', $merged],
            'orissa' => ['Orissa', 'Odisha'],
            'pondicherry' => ['pondicherry', 'Puducherry'],
            'uttaranchal' => ['Uttaranchal', 'Uttarakhand'],
            'nct' => ['NCT of Delhi', 'Delhi'],
            'ncr' => ['Delhi NCR', 'Delhi'],
            'new delhi' => ['New Delhi', 'Delhi'],
            'jammu' => ['Jammu & Kashmir', 'Jammu and Kashmir'],
            'andaman' => ['Andaman and Nicobar', 'Andaman and Nicobar Islands'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signedPost(array $payload)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        return $this->call('POST', '/api/v1/channel-orders', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DESK_CHANNEL' => StatutoryInvoiceChannel::RdServiceIn->value,
            'HTTP_X_DESK_TIMESTAMP' => $timestamp,
            'HTTP_X_DESK_SIGNATURE' => (new ChannelIngestAuthenticator)->signature($timestamp, $body, self::SECRET),
        ], $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $sourceId): array
    {
        return [
            'channel' => StatutoryInvoiceChannel::RdServiceIn->value,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'source_order_id' => $sourceId,
            'payment_status' => 'paid',
            'payment_provider' => 'cashfree',
            'payment_reference' => 'pay_'.$sourceId,
            'payment_method' => 'UPI',
            'currency' => 'INR',
            'customer' => [
                'name' => 'Walk-in',
                'phone' => '9000000001',
            ],
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'RADium Desk',
            'place_of_supply_state' => 'Delhi',
            'lines' => [[
                'description' => 'RD Service',
                'sku' => 'RD-SVC',
                'qty' => 1,
                'unit_price' => 100,
                'hsn_sac' => '998313',
                'gst_percentage' => 18,
                'taxable_value' => 100,
                'tax_total' => 18,
                'line_total' => 118,
            ]],
        ];
    }
}
