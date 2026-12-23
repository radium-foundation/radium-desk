<?php

namespace Tests\Feature\Orders;

use App\Enums\CommerceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\RdsDeskCommerceSerialSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RdsDeskCommerceSerialSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_channel_ingest_projects_commerce_metadata_serial_onto_linked_rds_order(): void
    {
        $user = User::factory()->create();

        $support = Order::query()->create([
            'order_id' => 'RDS90001',
            'customer_phone' => '9000000001',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-000901',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDS90001',
            'source_order_id' => 'RDS90001',
            'idempotency_key' => 'statutory:rdservice_in:commerce_order:RDS90001',
            'payload_hash' => 'hash',
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => '9000000001',
            'metadata' => ['serial_no' => '9479908'],
            'support_order_id' => $support->id,
            'seller_gstin' => '19AABCR0000A1Z5',
            'place_of_supply_state' => 'West Bengal',
            'received_at' => now(),
        ]);

        app(RdsDeskCommerceSerialSyncService::class)->syncFromCommerceOrder($commerce);

        $this->assertSame('9479908', $support->fresh()->serial_number);
    }

    public function test_commerce_projection_makes_serial_searchable_on_rds_order(): void
    {
        $user = User::factory()->create();

        $rds = Order::query()->create([
            'order_id' => 'RDS90002',
            'customer_phone' => '9222222222',
            'serial_number' => null,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        CommerceOrder::query()->create([
            'order_no' => 'CO-000902',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDS90002',
            'source_order_id' => 'RDS90002',
            'idempotency_key' => 'statutory:rdservice_in:commerce_order:RDS90002',
            'payload_hash' => 'hash-2',
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'metadata' => ['serial_no' => '9479908'],
            'support_order_id' => $rds->id,
            'seller_gstin' => '19AABCR0000A1Z5',
            'place_of_supply_state' => 'West Bengal',
            'received_at' => now(),
        ]);

        app(RdsDeskCommerceSerialSyncService::class)->syncForSupportOrder($rds);

        $this->assertTrue(
            Order::query()->where('serial_number', '9479908')->where('order_id', 'RDS90002')->exists()
        );
    }
}