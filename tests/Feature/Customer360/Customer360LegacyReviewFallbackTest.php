<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Mail\GoogleReviewRequestMail;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class Customer360LegacyReviewFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.com',
            'order_lookup.spokes.radiumbox_com.token' => 'desk-integration-token',
            'order_lookup.spokes.radiumbox_com.host' => '',
        ]);
    }

    public function test_rdp194_opens_with_storefront_and_google_fallback_when_radiumbox_has_no_signed_link(): void
    {
        [$operator] = $this->fixture('RDP194', 'MIS 100 V2 Single Iris Scanner', '2026-11-29 11:55:48');

        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/RDP194/review-links' => Http::response([
                'message' => 'Order not found',
            ], 404),
        ]);

        $response = $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => 'RDP194']))
            ->assertOk()
            ->assertJsonPath('order_code', 'RDP194')
            ->assertJsonPath('products.0.has_review_link', true)
            ->assertJsonMissingPath('products.0.signed_review_url')
            ->assertJsonPath('google_business.recommended_branch', 'mumbai')
            ->assertJsonMissingPath('google_business.mumbai_url')
            ->assertJsonMissingPath('google_business.delhi_url');

        $this->assertStringNotContainsString('https://radiumbox.com/product/single-iris-scanner-mantra-mis-100-v2', $response->getContent());
        $this->assertStringNotContainsString('https://ra8.in/mumbai', $response->getContent());
    }

    public function test_google_review_send_honors_mumbai_delhi_override(): void
    {
        [$operator] = $this->fixture('RDP194', 'MIS 100 V2 Single Iris Scanner', '2026-11-29 11:55:48', 'buyer@example.com');

        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/RDP194/review-links' => Http::response([
                'message' => 'Order not found',
            ], 404),
        ]);

        config(['mail.enabled' => true]);
        Mail::fake();

        $response = $this->actingAs($operator)
            ->postJson(route('customer-360.orders.review-requests', ['orderCode' => 'RDP194']), [
                'channel' => 'email',
                'target' => 'google',
                'google_branch' => 'delhi',
                'confirm_undelivered' => true,
            ])
            ->assertOk()
            ->assertJsonPath('channel', 'email')
            ->assertJsonMissingPath('message');

        $this->assertStringNotContainsString('https://ra8.in/delhi', $response->getContent());
        Mail::assertSent(GoogleReviewRequestMail::class, function (GoogleReviewRequestMail $mail): bool {
            return str_contains($mail->render(), 'https://ra8.in/delhi');
        });
    }

    public function test_pre_7_dec_rbp_falls_back_instead_of_404(): void
    {
        [$operator] = $this->fixture('RBP88', 'Evolis High Trust Regular Cleaning Kit', '2026-12-01 10:00:00');

        Http::fake([
            'https://radiumbox.com/api/integrations/v1/orders/RBP88/review-links' => Http::response([
                'message' => 'Order not found',
            ], 404),
        ]);

        $response = $this->actingAs($operator)
            ->getJson(route('customer-360.orders.review-links', ['orderCode' => 'RBP88']))
            ->assertOk()
            ->assertJsonPath('products.0.has_review_link', true)
            ->assertJsonMissingPath('products.0.signed_review_url');

        $this->assertStringNotContainsString('https://radiumbox.com/product/evolis-high-trust-regular-cleaning-kit-for-zenius-primacy-elypso-card-printers', $response->getContent());
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function fixture(string $orderCode, string $productName, string $createdAt, ?string $customerEmail = null): array
    {
        $operator = User::factory()->create(['is_active' => true, 'name' => 'Review Agent']);
        $operator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => $orderCode,
            'product_name' => $productName,
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456700',
            'customer_email' => $customerEmail,
            'status' => 'active',
            'created_by' => $operator->id,
        ]);
        $order->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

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

        return [$operator, $incident];
    }
}
