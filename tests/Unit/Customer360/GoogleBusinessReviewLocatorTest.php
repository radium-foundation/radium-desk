<?php

namespace Tests\Unit\Customer360;

use App\Models\CommerceOrder;
use App\Models\Order;
use App\Services\Customer360\GoogleBusinessReviewLocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleBusinessReviewLocatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_code_wins_over_state_and_pincode(): void
    {
        $order = Order::query()->create([
            'order_id' => 'RDP194',
            'customer_name' => 'Buyer',
            'status' => 'active',
        ]);
        CommerceOrder::query()->create([
            'order_no' => 'CO-RDP194',
            'channel' => 'rdservice_in',
            'source_type' => 'commerce_order',
            'source_id' => 'RDP194',
            'source_order_id' => 'RDP194',
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:RDP194',
            'payload_hash' => hash('sha256', 'RDP194'),
            'status' => 'invoiced',
            'invoice_eligible' => false,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'billing_state' => 'Madhya Pradesh',
            'billing_address_structured' => ['state' => 'Madhya Pradesh', 'pincode' => '485226'],
            'branch_code' => 'DELHI-RETAIL',
            'received_at' => now(),
        ]);

        $locator = app(GoogleBusinessReviewLocator::class);
        $this->assertSame('delhi', $locator->recommendedBranch($order));
        $this->assertSame('https://ra8.in/delhi', $locator->resolve($order)['url']);
        $this->assertSame('https://ra8.in/mumbai', $locator->resolve($order, 'mumbai')['url']);
    }

    public function test_west_state_and_pincode_route_to_mumbai_and_north_to_delhi(): void
    {
        $locator = app(GoogleBusinessReviewLocator::class);

        $mumbai = Order::query()->create(['order_id' => 'RBP10', 'status' => 'active']);
        CommerceOrder::query()->create([
            'order_no' => 'CO-RBP10',
            'channel' => 'radiumbox_com',
            'source_type' => 'commerce_order',
            'source_id' => 'RBP10',
            'source_order_id' => 'RBP10',
            'support_order_id' => $mumbai->id,
            'idempotency_key' => 'statutory:test:RBP10',
            'payload_hash' => hash('sha256', 'RBP10'),
            'status' => 'invoiced',
            'invoice_eligible' => false,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'billing_state' => 'Maharashtra',
            'received_at' => now(),
        ]);
        $this->assertSame('mumbai', $locator->recommendedBranch($mumbai));

        $delhi = Order::query()->create(['order_id' => 'RBP11', 'status' => 'active']);
        CommerceOrder::query()->create([
            'order_no' => 'CO-RBP11',
            'channel' => 'radiumbox_com',
            'source_type' => 'commerce_order',
            'source_id' => 'RBP11',
            'source_order_id' => 'RBP11',
            'support_order_id' => $delhi->id,
            'idempotency_key' => 'statutory:test:RBP11',
            'payload_hash' => hash('sha256', 'RBP11'),
            'status' => 'invoiced',
            'invoice_eligible' => false,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'billing_address_structured' => ['pincode' => '110001'],
            'received_at' => now(),
        ]);
        $this->assertSame('delhi', $locator->recommendedBranch($delhi));
    }
}
