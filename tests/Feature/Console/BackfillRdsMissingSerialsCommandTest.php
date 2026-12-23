<?php

namespace Tests\Feature\Console;

use App\Enums\CommerceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class BackfillRdsMissingSerialsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_reports_matches_without_writing(): void
    {
        $user = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RDS77001',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        CommerceOrder::query()->create([
            'order_no' => 'CO-077001',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDS77001',
            'source_order_id' => 'RDS77001',
            'idempotency_key' => 'k1',
            'payload_hash' => 'h1',
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'metadata' => ['serial_no' => '1002003'],
            'support_order_id' => $order->id,
            'received_at' => now(),
        ]);

        Artisan::call('desk:backfill-rds-missing-serials', ['--dry-run' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertSame(1, $payload['matched_count']);
        $this->assertSame(0, $payload['updated_count']);
        $this->assertTrue($payload['dry_run']);
        $this->assertSame('1002003', $payload['samples']['RDS77001']);
        $this->assertNull($order->fresh()->serial_number);
    }

    public function test_apply_is_idempotent(): void
    {
        $user = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RDS77002',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        CommerceOrder::query()->create([
            'order_no' => 'CO-077002',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDS77002',
            'source_order_id' => 'RDS77002',
            'idempotency_key' => 'k2',
            'payload_hash' => 'h2',
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'metadata' => ['serial_no' => '1002004'],
            'support_order_id' => $order->id,
            'received_at' => now(),
        ]);

        Artisan::call('desk:backfill-rds-missing-serials', ['--apply' => true]);
        $first = json_decode(Artisan::output(), true);
        $this->assertSame(1, $first['updated_count']);
        $this->assertSame('1002004', $order->fresh()->serial_number);

        Artisan::call('desk:backfill-rds-missing-serials', ['--apply' => true]);
        $second = json_decode(Artisan::output(), true);
        $this->assertSame(0, $second['matched_count']);
        $this->assertSame(0, $second['updated_count']);
    }

    public function test_requires_exactly_one_mode_flag(): void
    {
        $exit = Artisan::call('desk:backfill-rds-missing-serials');

        $this->assertSame(1, $exit);
    }
}