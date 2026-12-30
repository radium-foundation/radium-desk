<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Mail\GoogleReviewRequestMail;
use App\Mail\ProductReviewRequestMail;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Customer360\ProductReviewRequestAuditTrail;
use App\Services\IncidentReferenceService;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360ProductReviewRequestTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER_CODE = 'RBP3060';

    private const REVIEW_URL = 'https://radiumbox.com/review/order/abc123';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RolePermissionSeeder::class);
        config([
            'mail.enabled' => true,
            'ira.business_timeline.enabled' => true,
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.com',
            'order_lookup.spokes.radiumbox_com.token' => 'desk-integration-token',
            'order_lookup.spokes.radiumbox_com.host' => '',
            'order_lookup.spokes.radiumbox_com.connect_timeout_seconds' => 3,
            'order_lookup.spokes.radiumbox_com.timeout_seconds' => 8,
            'services.reviews.google_business_url' => null,
            'whatsapp_cloud.enabled' => false,
        ]);
    }

    public function test_review_links_merge_sent_label_and_keep_the_integration_token_on_the_server(): void
    {
        [$operator, $incident] = $this->fixture();
        $this->fakeReviewLinks([
            $this->product('11', 'MFS110', submitted: true, rating: 5),
            $this->product('22', 'BluPrints SAMPANN', submitted: false),
        ]);

        AuditLog::query()->create([
            'user_id' => $operator->id,
            'event' => ProductReviewRequestAuditTrail::EVENT_SENT,
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'new_values' => [
                'channel' => 'whatsapp',
                'target' => 'product',
                'order_code' => self::ORDER_CODE,
                'product_id' => '22',
                'product_name' => 'BluPrints SAMPANN',
            ],
        ]);

        $response = $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk()
            ->assertJsonPath('order_code', self::ORDER_CODE)
            ->assertJsonPath('products.0.review_submitted', true)
            ->assertJsonPath('products.0.rating', 5)
            ->assertJsonPath('products.1.product_id', '22')
            ->assertJsonPath('products.1.has_review_link', true)
            ->assertJsonPath('google_business.recommended_branch', 'mumbai')
            ->assertJsonMissingPath('products.1.signed_review_url')
            ->assertJsonMissingPath('products.1.message')
            ->assertJsonMissingPath('google_business.url')
            ->assertJsonMissingPath('google_business.mumbai_url')
            ->assertJsonMissingPath('google_business.delhi_url')
            ->assertJsonMissingPath('google_business.whatsapp_url');

        $this->assertMatchesRegularExpression('/^Sent · \d{2}:\d{2}$/', (string) $response->json('products.1.sent_label'));
        $this->assertStringNotContainsString('desk-integration-token', $response->getContent());
        $this->assertStringNotContainsString(self::REVIEW_URL, $response->getContent());
        $this->assertStringNotContainsString('https://ra8.in/mumbai', $response->getContent());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), '/api/integrations/v1/orders/'.self::ORDER_CODE.'/review-links')
            && $request->hasHeader('Authorization', 'Bearer desk-integration-token'));
    }

    public function test_copied_audit_rows_are_not_labeled_as_sent(): void
    {
        [$operator, $incident] = $this->fixture();
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        AuditLog::query()->create([
            'user_id' => $operator->id,
            'event' => ProductReviewRequestAuditTrail::EVENT_COPIED,
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'new_values' => [
                'channel' => 'copy',
                'target' => 'product',
                'order_code' => self::ORDER_CODE,
                'product_id' => '22',
                'product_name' => 'BluPrints SAMPANN',
            ],
        ]);

        $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk()
            ->assertJsonPath('products.0.sent_label', null)
            ->assertJsonPath('products.0.sent_at', null);
    }

    public function test_radiumbox_not_found_is_a_client_error_and_not_a_server_error(): void
    {
        [$operator] = $this->fixture();
        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/'.self::ORDER_CODE.'/review-links' => Http::response([
                'message' => 'Order not found',
            ], 404),
        ]);

        $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertNotFound()
            ->assertJsonPath('message', 'Order not found');
    }

    public function test_radiumbox_timeout_fails_closed_without_a_server_error(): void
    {
        [$operator] = $this->fixture();
        Http::fake(function (): void {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertStatus(503)
            ->assertJsonPath('message', 'Review links are temporarily unavailable.');
    }

    public function test_email_send_is_logged_on_the_customer_timeline(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'buyer@example.com');
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('channel', 'email')
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('message')
            ->assertJsonMissingPath('whatsapp_url');

        $this->assertStringNotContainsString(self::REVIEW_URL, $response->getContent());

        Mail::assertSent(ProductReviewRequestMail::class, function (ProductReviewRequestMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('buyer@example.com')
                && str_contains($html, 'honest feedback')
                && str_contains($html, self::REVIEW_URL)
                && ! str_contains(strtolower($html), 'discount')
                && ! str_contains(strtolower($html), 'cashback')
                && ! str_contains(strtolower($html), '5 star');
        });

        $audit = AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->first();
        $this->assertNotNull($audit);
        $this->assertSame('email', $audit->new_values['channel'] ?? null);
        $this->assertSame('22', $audit->new_values['product_id'] ?? null);
        $this->assertSame('***@example.com', $audit->new_values['recipient'] ?? null);

        $timeline = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());
        $this->assertTrue($timeline->items()->contains(
            fn ($item): bool => str_contains(strtolower($item->title), 'product review request emailed'),
        ));
    }

    public function test_copy_channel_is_rejected(): void
    {
        [$operator] = $this->fixture();
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'copy',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422);

        Mail::assertNothingSent();
        $this->assertSame(0, AuditLog::query()->whereIn('event', [
            ProductReviewRequestAuditTrail::EVENT_SENT,
            ProductReviewRequestAuditTrail::EVENT_COPIED,
        ])->count());
    }

    public function test_whatsapp_requires_cloud_and_does_not_return_a_wa_me_link(): void
    {
        [$operator] = $this->fixture();
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422);

        $this->assertStringNotContainsString('wa.me', $response->getContent());
        Mail::assertNothingSent();
        $this->assertSame(0, AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->count());
    }

    public function test_guest_and_user_without_customer_360_access_are_rejected(): void
    {
        $this->fixture();

        $this->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertRedirect(route('login'));

        $outsider = User::factory()->create(['is_active' => true]);

        $this->actingAs($outsider)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertForbidden();
    }

    public function test_undelivered_shipment_requires_confirmation_before_send(): void
    {
        [$operator] = $this->fixture(customerEmail: 'buyer@example.com');
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'product_id' => '22',
            ])
            ->assertStatus(409)
            ->assertJsonPath('needs_confirmation', true)
            ->assertJsonPath('message', 'Shipment not marked Delivered yet — send anyway?');

        $this->assertSame(0, AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->count());
    }

    public function test_delivered_shipment_sends_without_an_extra_confirmation(): void
    {
        [$operator] = $this->fixture(customerEmail: 'buyer@example.com', delivered: true);
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'product_id' => '22',
            ])
            ->assertOk()
            ->assertJsonPath('channel', 'email');
    }

    public function test_email_uses_the_fresh_server_side_review_link(): void
    {
        [$operator] = $this->fixture(customerEmail: 'buyer@example.com');
        $freshUrl = self::REVIEW_URL.'?expires=1730000001&signature=fresh';

        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/'.self::ORDER_CODE.'/review-links' => Http::response([
                'order_code' => self::ORDER_CODE,
                'products' => [
                    $this->productWithUrl('22', 'BluPrints SAMPANN', $freshUrl, submitted: false),
                ],
            ], 200),
        ]);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'product_id' => '22',
                'signed_review_url' => self::REVIEW_URL.'?expires=1730000000&signature=stale',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('channel', 'email');

        Mail::assertSent(ProductReviewRequestMail::class, function (ProductReviewRequestMail $mail): bool {
            $html = $mail->render();

            return str_contains($html, '/review/order/abc123')
                && str_contains($html, 'signature=fresh')
                && ! str_contains($html, 'signature=stale');
        });
    }

    public function test_send_rejects_unknown_product(): void
    {
        [$operator] = $this->fixture(customerEmail: 'buyer@example.com');
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'product_id' => '99',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The review link does not match this order.');
    }

    public function test_google_business_row_is_omitted_until_configured_and_email_can_send(): void
    {
        [$operator] = $this->fixture(customerEmail: 'buyer@example.com');
        $this->fakeReviewLinks([$this->product('22', 'BluPrints SAMPANN', submitted: false)]);

        $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk()
            ->assertJsonPath('google_business.recommended_branch', 'mumbai')
            ->assertJsonMissingPath('google_business.url');

        config(['services.reviews.google_business_mumbai_url' => 'https://g.page/radium-mumbai']);

        $response = $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk()
            ->assertJsonPath('google_business.recommended_branch', 'mumbai')
            ->assertJsonMissingPath('google_business.url');

        $this->assertStringNotContainsString('https://g.page/radium-mumbai', $response->getContent());

        $send = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'target' => 'google',
                'google_branch' => 'mumbai',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('channel', 'email')
            ->assertJsonMissingPath('message')
            ->assertJsonMissingPath('whatsapp_url');

        $this->assertStringNotContainsString('https://g.page/radium-mumbai', $send->getContent());

        Mail::assertSent(GoogleReviewRequestMail::class, function (GoogleReviewRequestMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('buyer@example.com')
                && str_contains($html, 'honest feedback')
                && str_contains($html, 'https://g.page/radium-mumbai')
                && str_contains($html, 'Mumbai')
                && ! str_contains(strtolower($html), '5 star');
        });

        $audit = AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->first();
        $this->assertSame('google', $audit?->new_values['target'] ?? null);
        $this->assertStringNotContainsString('5 star', strtolower((string) $audit?->new_values['product_name']));
    }

    public function test_shipment_card_offers_send_review_for_radiumbox_hardware_orders(): void
    {
        [$operator, $incident] = $this->fixture(delivered: true);

        $this->actingAs($operator)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Shipment details', false)
            ->assertSee('data-c360-send-review', false)
            ->assertSee('Send Review', false)
            ->assertSee('/customer-360/orders/'.self::ORDER_CODE.'/review-links', false);
    }

    /**
     * @param  array<string, mixed>  $products
     */
    private function fakeReviewLinks(array $products): void
    {
        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/'.self::ORDER_CODE.'/review-links' => Http::response([
                'order_code' => self::ORDER_CODE,
                'products' => $products,
            ], 200),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function product(string $id, string $name, bool $submitted, ?int $rating = null): array
    {
        return $this->productWithUrl($id, $name, self::REVIEW_URL, $submitted, $rating);
    }

    /**
     * @return array<string, mixed>
     */
    private function productWithUrl(string $id, string $name, string $url, bool $submitted, ?int $rating = null): array
    {
        return [
            'product_id' => $id,
            'product_name' => $name,
            'signed_review_url' => $url,
            'review_submitted' => $submitted,
            'rating' => $rating,
        ];
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function fixture(?string $customerEmail = null, bool $delivered = false): array
    {
        $operator = User::factory()->create(['is_active' => true, 'name' => 'Review Agent']);
        $operator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => self::ORDER_CODE,
            'product_name' => 'BluPrints SAMPANN',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456700',
            'customer_email' => $customerEmail,
            'status' => 'active',
            'created_by' => $operator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Product review request',
            'description' => 'Product review request.',
            'status' => IncidentStatus::Open,
            'created_by' => $operator->id,
            'updated_by' => $operator->id,
            'assigned_to_user_id' => $operator->id,
        ]);

        if ($delivered) {
            $commerce = CommerceOrder::query()->create([
                'order_no' => 'CO-RBP3060',
                'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
                'source_type' => 'commerce_order',
                'source_id' => $order->order_id,
                'support_order_id' => $order->id,
                'idempotency_key' => 'statutory:test:RBP3060',
                'payload_hash' => hash('sha256', 'RBP3060'),
                'status' => CommerceOrderStatus::InvoicePending,
                'invoice_eligible' => true,
                'payment_status' => 'paid',
                'currency' => 'INR',
                'received_at' => now(),
            ]);

            $fulfilment = HardwareFulfilment::query()->create([
                'source_id' => $order->order_id,
                'commerce_order_id' => $commerce->id,
                'support_order_id' => $order->id,
                'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
                'source_type' => 'commerce_order',
                'idempotency_key' => $commerce->idempotency_key,
                'state' => HardwareFulfilmentState::AwbAssigned,
                'ingested_at' => now(),
            ]);

            Shipment::query()->create([
                'shipment_no' => 'HW-RBP3060',
                'commerce_order_id' => $commerce->id,
                'hardware_fulfilment_id' => $fulfilment->id,
                'provider' => 'shiprocket',
                'status' => ShipmentStatus::AwbAssigned,
                'external_order_id' => 'ext-order-rbp3060',
                'external_shipment_id' => 'ext-ship-rbp3060',
                'awb' => '77190077601',
                'provider_track_normalized' => 'delivered',
                'provider_tracked_at' => now(),
                'idempotency_key' => 'hw:review:'.Str::uuid(),
                'correlation_id' => (string) Str::uuid(),
            ]);
        }

        return [$operator, $incident];
    }
}
