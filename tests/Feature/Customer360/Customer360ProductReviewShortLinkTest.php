<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\ShortLink;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class Customer360ProductReviewShortLinkTest extends TestCase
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
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.com',
            'order_lookup.spokes.radiumbox_com.token' => 'desk-integration-token',
            'order_lookup.spokes.radiumbox_com.host' => '',
            'services.reviews.google_business_url' => null,
            'short_links.enabled' => true,
            'short_links.domain' => 'ra8.in',
            'short_links.scheme' => 'https',
        ]);
    }

    public function test_review_links_hide_urls_and_do_not_mint_short_links(): void
    {
        [$operator] = $this->fixture();
        $this->fakeReviewLinks();

        $response = $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk()
            ->assertJsonPath('products.0.has_review_link', true)
            ->assertJsonMissingPath('products.0.signed_review_url')
            ->assertJsonMissingPath('products.0.message');

        $this->assertStringNotContainsString(self::REVIEW_URL, $response->getContent());
        $this->assertStringNotContainsString('ra8.in', $response->getContent());
        $this->assertSame(0, ShortLink::query()->count());
    }

    public function test_send_mints_the_short_link_server_side_without_returning_it(): void
    {
        [$operator] = $this->fixture(customerEmail: 'buyer@example.com');
        $this->fakeReviewLinks();

        $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk();

        $this->assertSame(0, ShortLink::query()->count());

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'email',
                'product_id' => '22',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('message')
            ->assertJsonMissingPath('whatsapp_url');

        $this->assertSame(1, ShortLink::query()->count());
        $this->assertSame(self::REVIEW_URL, ShortLink::query()->first()?->target_url);
        $this->assertStringNotContainsString(self::REVIEW_URL, $response->getContent());
        $this->assertStringNotContainsString('https://ra8.in/', $response->getContent());
    }

    private function fakeReviewLinks(): void
    {
        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/'.self::ORDER_CODE.'/review-links' => Http::response([
                'order_code' => self::ORDER_CODE,
                'products' => [[
                    'product_id' => '22',
                    'product_name' => 'BluPrints SAMPANN',
                    'signed_review_url' => self::REVIEW_URL,
                    'review_submitted' => false,
                    'rating' => null,
                ]],
            ], 200),
        ]);
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function fixture(?string $customerEmail = null): array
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
        ]);

        return [$operator, $incident];
    }
}
