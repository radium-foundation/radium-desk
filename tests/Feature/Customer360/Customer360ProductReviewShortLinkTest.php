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
use Tests\TestCase;

class Customer360ProductReviewShortLinkTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER_CODE = 'RBP3060';

    private const REVIEW_URL = 'https://radiumbox.com/review/order/abc123';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.com',
            'order_lookup.spokes.radiumbox_com.token' => 'desk-integration-token',
            'order_lookup.spokes.radiumbox_com.host' => '',
            'services.reviews.google_business_url' => null,
        ]);
    }

    public function test_review_links_keep_original_urls_when_short_links_are_disabled(): void
    {
        config(['short_links.enabled' => false]);
        [$operator] = $this->fixture();
        $this->fakeReviewLinks();

        $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk()
            ->assertJsonPath('products.0.signed_review_url', self::REVIEW_URL);

        $this->assertSame(0, ShortLink::query()->count());
    }

    public function test_review_links_are_shortened_when_enabled_and_send_accepts_the_short_url(): void
    {
        config(['short_links.enabled' => true]);
        [$operator] = $this->fixture();
        $this->fakeReviewLinks();

        $response = $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => self::ORDER_CODE]))
            ->assertOk();

        $shortUrl = (string) $response->json('products.0.signed_review_url');
        $this->assertStringStartsWith('https://ra8.in/', $shortUrl);
        $this->assertStringContainsString($shortUrl, (string) $response->json('products.0.message'));
        $this->assertSame(1, ShortLink::query()->count());
        $this->assertSame(self::REVIEW_URL, ShortLink::query()->first()?->target_url);

        $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'copy',
                'product_id' => '22',
                'signed_review_url' => $shortUrl,
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertStringContainsString($shortUrl, (string) $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => self::ORDER_CODE]), [
                'channel' => 'copy',
                'product_id' => '22',
                'signed_review_url' => $shortUrl,
                'confirm_undelivered' => true,
            ])
            ->json('message'));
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
    private function fixture(): array
    {
        $operator = User::factory()->create(['is_active' => true, 'name' => 'Review Agent']);
        $operator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => self::ORDER_CODE,
            'product_name' => 'BluPrints SAMPANN',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456700',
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
