<?php

namespace Tests\Feature\Notifications;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookExpenseCategory;
use App\Enums\CommerceOrderStatus;
use App\Enums\OperationalAlertType;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CashBookEntry;
use App\Models\CommerceOrder;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\OperationalAcplNotification;
use App\Notifications\OperationalCashEntryNotification;
use App\Notifications\OperationalLowStockNotification;
use App\Notifications\OperationalShiprocketExceptionNotification;
use App\Services\Notifications\OperationalAlertDispatcher;
use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\ShipmentProviderTrackPersister;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class OperationalRoleAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'operational_role_alerts.low_stock_branch_codes' => ['DELHI-RETAIL'],
            'operational_role_alerts.low_stock_cover_days' => 7,
            'operational_role_alerts.low_stock_lookback_days' => 30,
            'operational_role_alerts.acpl_wallet_low_threshold' => 5000,
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
    }

    public function test_operational_alerts_route_only_to_configured_roles(): void
    {
        config([
            'desk_notification_routing.low_stock_emails' => [],
            'desk_notification_routing.operational_alerts.low_stock' => null,
            'desk_notification_routing.shiprocket_rto_emails' => [],
            'desk_notification_routing.shiprocket_exception_emails' => [],
            'desk_notification_routing.operational_alerts.shiprocket_exception' => 'desk_notification_routing.shiprocket_exception_emails',
        ]);

        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $hardware = $this->userWithRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $opsAdmin = $this->userWithRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $superAdmin = $this->userWithRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $hooks = app(OperationalAlertHooks::class);

        Cache::flush();

        $hooks->acplLowBalance(1000, 5000);
        $this->assertSame(1, $admin->notifications()->where('type', OperationalAcplNotification::class)->count());
        $this->assertSame(1, $opsAdmin->notifications()->where('type', OperationalAcplNotification::class)->count());
        $this->assertSame(1, $superAdmin->notifications()->where('type', OperationalAcplNotification::class)->count());
        $this->assertSame(0, $hardware->notifications()->where('type', OperationalAcplNotification::class)->count());
        $this->assertSame(0, $agent->notifications()->where('type', OperationalAcplNotification::class)->count());

        Cache::flush();

        $product = $this->serializedProduct();
        $branch = $this->branch();
        $hooks->lowStockAfterDeduction($product, $branch, 2);
        $this->assertGreaterThan(0, $hardware->notifications()->where('type', OperationalLowStockNotification::class)->count());
        $this->assertGreaterThan(0, $admin->notifications()->where('type', OperationalLowStockNotification::class)->count());
        $this->assertSame(0, $agent->notifications()->where('type', OperationalLowStockNotification::class)->count());

        Cache::flush();

        $shipment = $this->shipment('AWB-OPS-1');
        $hooks->shiprocketException($shipment, 'ndr', 'Delivery failed at hub');
        $this->assertGreaterThan(0, $hardware->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $admin->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $opsAdmin->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $superAdmin->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $agent->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
    }

    public function test_cash_entry_alert_excludes_submitter(): void
    {
        $submitter = $this->userWithRole(RolePermissionSeeder::ROLE_EMPLOYEE);
        $approver = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);

        Cache::flush();

        $entry = CashBookEntry::query()->create([
            'entry_no' => 'CB-TEST-1',
            'type' => CashBookEntryType::Expense->value,
            'amount' => '2500.00',
            'category' => CashBookExpenseCategory::Miscellaneous->value,
            'remark' => 'Needs approval',
            'entry_date' => now()->toDateString(),
            'created_by' => $submitter->id,
            'status' => CashBookEntryStatus::PendingApproval->value,
        ]);

        app(OperationalAlertHooks::class)->cashEntryPendingApproval($entry, $submitter);

        $this->assertGreaterThan(0, $approver->notifications()->where('type', OperationalCashEntryNotification::class)->count());
        $this->assertSame(0, $submitter->notifications()->where('type', OperationalCashEntryNotification::class)->count());
    }

    public function test_low_stock_dedup_suppresses_repeat_within_cooldown(): void
    {
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $product = $this->serializedProduct();
        $branch = $this->branch();

        Cache::flush();

        $hooks = app(OperationalAlertHooks::class);
        $hooks->lowStockAfterDeduction($product, $branch, 5);
        $hooks->lowStockAfterDeduction($product, $branch, 4);

        $this->assertSame(1, $admin->notifications()->where('type', OperationalLowStockNotification::class)->count());
    }

    public function test_notification_payload_has_title_message_and_url(): void
    {
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);

        Cache::flush();

        $hooks = app(OperationalAlertHooks::class);
        $hooks->acplApiFailure('wallet', 'Wallet sync failed');
        $hooks->acplApiFailure('wallet', 'Wallet sync failed');
        $hooks->acplApiFailure('wallet', 'Wallet sync failed');

        $row = $admin->notifications()->first();
        $this->assertNotNull($row);

        $data = $row->data;
        $this->assertNotEmpty($data['title'] ?? null);
        $this->assertNotEmpty($data['message'] ?? null);
        $this->assertNotEmpty($data['url'] ?? null);
        $this->assertNotEmpty($data['dedupe_key'] ?? null);
    }

    public function test_tracking_persist_continues_when_exception_alert_hook_fails(): void
    {
        $this->mock(OperationalAlertHooks::class, function ($mock): void {
            $mock->shouldReceive('shiprocketException')->andThrow(new RuntimeException('alert failed'));
        });

        $shipment = $this->shipment('AWB-SAFE-1');
        $shipment->forceFill([
            'provider_track_normalized' => ShiprocketTrackNormalized::InTransit->value,
        ])->save();

        $track = new ShiprocketTrackResult(provider: 'shiprocket', status: 'UNDELIVERED');

        $saved = app(ShipmentProviderTrackPersister::class)->persist($shipment, $track, [
            'provider_track_status' => 'UNDELIVERED',
            'normalized' => ShiprocketTrackNormalized::Ndr,
        ]);

        $this->assertSame(ShiprocketTrackNormalized::Ndr->value, $saved->provider_track_normalized);
    }

    public function test_shiprocket_ndr_tracking_dispatches_exception_alert(): void
    {
        $hardware = $this->userWithRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);

        Cache::flush();

        config([
            'desk_notification_routing.shiprocket_exception_emails' => [],
            'desk_notification_routing.operational_alerts.shiprocket_exception' => 'desk_notification_routing.shiprocket_exception_emails',
        ]);

        $shipment = $this->shipment('AWB-NDR-1');
        $shipment->forceFill([
            'provider_track_normalized' => ShiprocketTrackNormalized::InTransit->value,
        ])->save();

        $track = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'UNDELIVERED',
        );

        app(ShipmentProviderTrackPersister::class)->persist($shipment, $track, [
            'provider_track_status' => 'UNDELIVERED',
            'normalized' => ShiprocketTrackNormalized::Ndr,
        ]);

        $this->assertSame(1, $hardware->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
        $this->assertSame(0, $admin->notifications()->where('type', OperationalShiprocketExceptionNotification::class)->count());
    }

    public function test_dispatcher_dispatch_safely_swallows_exceptions(): void
    {
        $dispatcher = \Mockery::mock(OperationalAlertDispatcher::class)->makePartial();
        $dispatcher->shouldReceive('resolveRecipients')->andThrow(new RuntimeException('resolver blew up'));
        $this->app->instance(OperationalAlertDispatcher::class, $dispatcher);

        $dispatcher->dispatchSafely(
            OperationalAlertType::Acpl,
            new OperationalAcplNotification('t', 'm', 'https://example.test', 'k', 'api_error'),
            'k',
            OperationalAcplNotification::class,
        );

        $this->assertTrue(true);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function branch(): InventoryBranch
    {
        return InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
    }

    private function serializedProduct(): InventoryProduct
    {
        return InventoryProduct::query()->create([
            'sku' => 'OPS-SKU-'.uniqid(),
            'name' => 'Ops Serialized',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_active' => true,
            'is_serialized' => true,
            'reorder_level' => 10,
        ]);
    }

    private function shipment(string $awb): Shipment
    {
        $sourceId = 'ops-'.$awb;
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'ops:test:'.$awb,
            'payload_hash' => hash('sha256', $awb),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        return Shipment::query()->create([
            'shipment_no' => 'SH-'.$awb,
            'commerce_order_id' => $commerce->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'order-'.$awb,
            'external_shipment_id' => 'ship-'.$awb,
            'awb' => $awb,
            'idempotency_key' => 'ops:ship:'.$awb,
            'correlation_id' => (string) Str::uuid(),
        ]);
    }
}
