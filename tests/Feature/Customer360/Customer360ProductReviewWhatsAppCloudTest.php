<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\ShortLink;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Customer360\Customer360ProductReviewService;
use App\Services\Customer360\ProductReviewRequestAuditTrail;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Customer360ProductReviewWhatsAppCloudTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER_CODE = 'RBP3060';

    private const REVIEW_URL = 'https://radiumbox.com/review/order/abc123';

    private const CUSTOMER_PHONE = '919123456700';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.com',
            'order_lookup.spokes.radiumbox_com.token' => 'desk-integration-token',
            'order_lookup.spokes.radiumbox_com.host' => '',
            'order_lookup.spokes.radiumbox_com.connect_timeout_seconds' => 3,
            'order_lookup.spokes.radiumbox_com.timeout_seconds' => 8,
            'services.reviews.google_business_url' => null,
            'short_links.enabled' => true,
            'short_links.domain' => 'ra8.in',
            'short_links.scheme' => 'https',
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.product_review_request_template_name' => 'radium_product_review_request',
            'whatsapp_cloud.product_review_request_template_language' => 'en',
        ]);
    }

    public function test_whatsapp_inside_service_window_still_sends_product_review_template(): void
    {
        [$operator] = $this->fixture();
        $this->recordInboundCustomerMessage();
        $this->fakeReviewLinksAndGraph();

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('channel', 'whatsapp')
            ->assertJsonPath('delivery_mode', 'whatsapp_template')
            ->assertJsonMissingPath('whatsapp_url')
            ->assertJsonMissingPath('message');

        $this->assertMatchesRegularExpression('/^Sent · \d{2}:\d{2}$/', (string) $response->json('sent_label'));
        $this->assertStringNotContainsString(self::REVIEW_URL, $response->getContent());
        $this->assertStringNotContainsString('wa.me', $response->getContent());

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return str_contains($request->url(), 'graph.facebook.com/v25.0/555666777/messages')
                && ($payload['type'] ?? null) === 'template'
                && ($payload['template']['name'] ?? null) === 'radium_product_review_request';
        });
        Http::assertNotSent(fn (Request $request): bool => ($request->data()['type'] ?? null) === 'text');

        $audit = AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->first();
        $this->assertNotNull($audit);
        $this->assertSame($operator->id, $audit->user_id);
        $this->assertSame('whatsapp', $audit->new_values['channel'] ?? null);
        $this->assertSame('22', $audit->new_values['product_id'] ?? null);
    }

    public function test_whatsapp_outside_service_window_sends_product_review_template(): void
    {
        [$operator] = $this->fixture();
        $this->fakeReviewLinksAndGraph();

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonMissingPath('whatsapp_url')
            ->assertJsonPath('delivery_mode', 'whatsapp_template');

        $shortCode = (string) ShortLink::query()->value('slug');
        $this->assertNotSame('', $shortCode);

        Http::assertSent(function (Request $request) use ($shortCode): bool {
            $payload = $request->data();
            $components = $payload['template']['components'] ?? [];
            $body = collect($components)->firstWhere('type', 'body');
            $button = collect($components)->firstWhere('type', 'button');

            return str_contains($request->url(), 'graph.facebook.com/v25.0/555666777/messages')
                && ($payload['type'] ?? null) === 'template'
                && ($payload['template']['name'] ?? null) === 'radium_product_review_request'
                && ($payload['template']['language']['code'] ?? null) === 'en'
                && ($body['parameters'][0]['text'] ?? null) === 'Hardware Buyer'
                && ($body['parameters'][1]['text'] ?? null) === self::ORDER_CODE
                && ($body['parameters'][2]['text'] ?? null) === 'BluPrints SAMPANN'
                && ($button['sub_type'] ?? null) === 'url'
                && ($button['index'] ?? null) === '0'
                && ($button['parameters'][0]['text'] ?? null) === $shortCode;
        });

        $stored = WhatsAppCloudMessage::query()->where('direction', 'outbound')->first();
        $this->assertNotNull($stored);
        $this->assertSame('template', $stored->message_type);
        $this->assertSame($operator->id, $stored->sent_by_user_id);
        $this->assertStringContainsString('Hardware Buyer', (string) $stored->body);
        $this->assertStringContainsString(self::ORDER_CODE, (string) $stored->body);
        $this->assertStringContainsString('BluPrints SAMPANN', (string) $stored->body);
        $this->assertStringNotContainsString(self::REVIEW_URL, (string) $stored->body);
        $this->assertStringNotContainsString('https://ra8.in/', (string) $stored->body);

        $audit = AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->first();
        $this->assertSame($operator->id, $audit?->user_id);
    }

    public function test_whatsapp_fails_closed_when_review_url_is_not_shortened(): void
    {
        config(['short_links.enabled' => false]);
        [$operator] = $this->fixture();
        $this->fakeReviewLinksAndGraph();

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422);

        $this->assertStringNotContainsString('wa.me', $response->getContent());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'graph.facebook.com'));
        $this->assertSame(0, ShortLink::query()->count());
        $this->assertSame(0, AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->count());
    }

    public function test_whatsapp_fails_closed_when_cloud_is_disabled(): void
    {
        config(['whatsapp_cloud.enabled' => false]);
        [$operator] = $this->fixture();
        $this->fakeReviewLinksAndGraph();

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422);

        $this->assertStringNotContainsString('wa.me', $response->getContent());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_google_whatsapp_sends_direct_text_inside_the_service_window(): void
    {
        [$operator] = $this->fixture();
        $this->recordInboundCustomerMessage();
        $this->fakeReviewLinksAndGraph();

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'target' => 'google',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('delivery_mode', 'direct_text')
            ->assertJsonMissingPath('whatsapp_url')
            ->assertJsonMissingPath('message');

        $this->assertStringNotContainsString('wa.me', $response->getContent());
        $this->assertStringNotContainsString('https://ra8.in/mumbai', $response->getContent());

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return str_contains($request->url(), 'graph.facebook.com/v25.0/555666777/messages')
                && ($payload['type'] ?? null) === 'text'
                && ($payload['to'] ?? null) === self::CUSTOMER_PHONE
                && str_contains((string) ($payload['text']['body'] ?? ''), 'honest feedback');
        });
    }

    public function test_google_whatsapp_outside_service_window_asks_for_email(): void
    {
        [$operator] = $this->fixture();
        $this->fakeReviewLinksAndGraph();

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'target' => 'google',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', Customer360ProductReviewService::GOOGLE_WHATSAPP_OUTSIDE_WINDOW);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'graph.facebook.com'));
        $this->assertSame(0, AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->count());
    }

    public function test_google_whatsapp_asks_for_email_when_meta_rejects_direct_text(): void
    {
        [$operator] = $this->fixture();
        $this->recordInboundCustomerMessage();
        $this->fakeReviewLinksAndGraph(rejectDirectText: true);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'target' => 'google',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', Customer360ProductReviewService::GOOGLE_WHATSAPP_OUTSIDE_WINDOW);

        $this->assertSame(0, AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->count());
    }

    public function test_whatsapp_cloud_api_error_does_not_record_a_send(): void
    {
        [$operator] = $this->fixture();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/review-links')) {
                return Http::response($this->reviewLinksPayload(), 200);
            }

            return Http::response([
                'error' => ['message' => 'Template name does not exist', 'code' => 132001],
            ], 400);
        });

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The review request could not be sent on WhatsApp.');

        $this->assertSame(0, AuditLog::query()->where('event', ProductReviewRequestAuditTrail::EVENT_SENT)->count());
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_blank_customer_name_falls_back_to_customer_on_the_template(): void
    {
        [$operator] = $this->fixture(customerName: '');
        $this->fakeReviewLinksAndGraph();

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'whatsapp',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('delivery_mode', 'whatsapp_template');

        Http::assertSent(function (Request $request): bool {
            $components = $request->data()['template']['components'] ?? [];
            $body = collect($components)->firstWhere('type', 'body');

            return ($body['parameters'][0]['text'] ?? null) === 'Customer';
        });
    }

    private function fakeReviewLinksAndGraph(bool $rejectDirectText = false): void
    {
        Http::fake(function (Request $request) use ($rejectDirectText) {
            if (str_contains($request->url(), '/review-links')) {
                return Http::response($this->reviewLinksPayload(), 200);
            }

            if (str_contains($request->url(), 'graph.facebook.com')) {
                if ($rejectDirectText && ($request->data()['type'] ?? null) === 'text') {
                    return Http::response([
                        'error' => [
                            'message' => '(#131047) Re-engagement message',
                            'code' => 131047,
                        ],
                    ], 400);
                }

                return Http::response([
                    'messages' => [['id' => 'wamid.REVIEW'.substr(sha1($request->body()), 0, 8)]],
                ], 200);
            }

            return Http::response(['message' => 'unexpected '.$request->url()], 500);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewLinksPayload(): array
    {
        return [
            'order_code' => self::ORDER_CODE,
            'products' => [[
                'product_id' => '22',
                'product_name' => 'BluPrints SAMPANN',
                'signed_review_url' => self::REVIEW_URL,
                'review_submitted' => false,
                'rating' => null,
            ]],
        ];
    }

    private function recordInboundCustomerMessage(): void
    {
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.REVIEW1',
            'phone_number_id' => '555666777',
            'wa_id' => self::CUSTOMER_PHONE,
            'customer_phone' => self::CUSTOMER_PHONE,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello',
            'media_status' => 'none',
            'delivery_status' => 'received',
        ]);
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function fixture(?string $customerName = 'Hardware Buyer'): array
    {
        $operator = User::factory()->create(['is_active' => true, 'name' => 'Review Agent']);
        $operator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => self::ORDER_CODE,
            'product_name' => 'BluPrints SAMPANN',
            'customer_name' => $customerName,
            'customer_phone' => self::CUSTOMER_PHONE,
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
        ]);

        return [$operator, $incident];
    }
}
