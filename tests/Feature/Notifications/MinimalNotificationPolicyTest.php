<?php

namespace Tests\Feature\Notifications;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookIncomeSource;
use App\Enums\IncidentSource;
use App\Enums\LateLoginGateInAppKind;
use App\Enums\TodoPriority;
use App\Enums\TodoStatus;
use App\Models\CashBookEntry;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventoryStockBalance;
use App\Models\LeaveRequestAmendment;
use App\Models\Order;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\AcplLowBalanceNotification;
use App\Notifications\CashBookEntryCreatedNotification;
use App\Notifications\LateLoginGateNotification;
use App\Notifications\LeaveAmendmentSubmittedNotification;
use App\Notifications\LowStockAlertNotification;
use App\Notifications\ServiceCaseAssignedNotification;
use App\Notifications\ShiprocketLowBalanceNotification;
use App\Notifications\TodoAssignedNotification;
use App\Notifications\TransactionCompletedNotification;
use App\Services\CashBook\CashBookEntryService;
use App\Services\IncidentReferenceService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Shipping\Support\FakeShiprocketGateway;
use Tests\TestCase;

class MinimalNotificationPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'notifications.minimal_in_app_mode' => true,
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
        ]);

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_agent_in_app_allowlist_blocks_noisy_notifications(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $assigner = User::factory()->create();
        $todo = Todo::query()->create([
            'created_by' => $assigner->id,
            'assigned_to' => $agent->id,
            'title' => 'Follow up customer',
            'status' => TodoStatus::Open,
            'priority' => TodoPriority::Normal,
        ]);

        $agent->notify(new TodoAssignedNotification($todo, $assigner));
        $this->assertSame(1, $agent->notifications()->count());

        $incident = $this->incidentFor($agent);
        $agent->notify(new ServiceCaseAssignedNotification($incident, $agent));
        $this->assertSame(1, $agent->notifications()->count());

        $order = Order::query()->create([
            'order_id' => 'RD-BLOCK-1',
            'serial_number' => 'SN-BLOCK',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
        $agent->notify(new TransactionCompletedNotification($order, 'TX-1', $agent));
        $this->assertSame(1, $agent->notifications()->count());
    }

    public function test_admin_and_shipra_and_superadmin_allowlists(): void
    {
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN, 'admin@radiumbox.com');
        $admin->notify(new LowStockAlertNotification([['sku' => 'MFS110', 'name' => 'MFS', 'qty' => 2]], 5));
        $admin->notify(new ShiprocketLowBalanceNotification(800, 1000));
        $this->assertSame(2, $admin->notifications()->count());

        $shipra = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN, 'shipra@radiumbox.com');
        $shipra->notify(new AcplLowBalanceNotification(5000, 10000));
        $this->assertSame(1, $shipra->notifications()->count());
        $shipra->notify(new ShiprocketLowBalanceNotification(800, 1000));
        $this->assertSame(1, $shipra->notifications()->count());

        $superAdmin = $this->userWithRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        $actor = User::factory()->create();
        $entry = CashBookEntry::query()->create([
            'entry_no' => 'CB-TEST-1',
            'type' => CashBookEntryType::Income->value,
            'amount' => 100,
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Test',
            'entry_date' => now()->toDateString(),
            'created_by' => $actor->id,
            'status' => CashBookEntryStatus::Posted->value,
            'locked_at' => now(),
        ]);
        $superAdmin->notify(new CashBookEntryCreatedNotification($entry, $actor));
        $incident = $this->incidentFor($superAdmin);
        $superAdmin->notify(new ServiceCaseAssignedNotification($incident, $superAdmin));
        $this->assertSame(1, $superAdmin->notifications()->count());
    }

    public function test_minimal_mode_can_be_disabled(): void
    {
        config(['notifications.minimal_in_app_mode' => false]);

        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($agent);
        $agent->notify(new ServiceCaseAssignedNotification($incident, $agent));

        $this->assertSame(1, $agent->notifications()->count());
    }

    public function test_cash_book_create_notifies_other_super_admin_only(): void
    {
        $this->seed(FinanceMasterDataSeeder::class);

        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $recipient = User::factory()->create(['is_active' => true]);
        $recipient->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        app(CashBookEntryService::class)->create($actor, [
            'type' => CashBookEntryType::Income->value,
            'amount' => '250.00',
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Test cash sale',
            'entry_date' => now()->toDateString(),
        ]);

        $this->assertSame(0, $actor->notifications()->count());
        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertSame(CashBookEntryCreatedNotification::class, $recipient->notifications()->value('type'));
    }

    public function test_operational_alerts_command_respects_thresholds_and_daily_dedup(): void
    {
        Cache::flush();

        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN, 'ops-admin@radiumbox.com');
        $superAdmin = $this->userWithRole(RolePermissionSeeder::ROLE_SUPERADMIN, 'owner@radiumbox.com');
        $shipra = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN, 'shipra@radiumbox.com');

        $product = InventoryProduct::query()->create([
            'sku' => 'LOW-STOCK-1',
            'name' => 'Low stock device',
            'is_serialized' => true,
            'is_active' => true,
            'unit_price' => 100,
            'unit_cost' => 50,
            'gst_percentage' => 18,
            'uqc' => 'NOS',
        ]);
        $branch = InventoryBranch::query()->create([
            'code' => 'TEST-BR',
            'name' => 'Test Branch',
            'is_active' => true,
        ]);
        InventoryStockBalance::query()->create([
            'balance_key' => InventoryStockBalance::keyFor($product->id, null, $branch->id),
            'product_id' => $product->id,
            'branch_id' => $branch->id,
            'available_qty' => 2,
            'reserved_qty' => 0,
        ]);

        $shiprocketGateway = new FakeShiprocketGateway;
        $shiprocketGateway->walletBalanceAmount = '400.00';
        $this->app->instance(ShiprocketGateway::class, $shiprocketGateway);

        config([
            'shipping.enabled' => true,
            'shipping.provider' => 'shiprocket',
            'shipping.http_enabled' => true,
            'shipping.api_email' => 'ship@example.test',
            'shipping.api_password' => 'secret',
            'startek.enabled' => true,
            'startek.base_url' => 'https://startek.test',
            'startek.username' => 'user',
            'startek.password' => 'pass',
        ]);

        Cache::put('startek.acpl.wallet.summary', [
            'available_credit' => 3000,
            'list_prices' => [],
            'discounted_prices' => [],
            'self_discount_percent' => null,
            'other_discount_percent' => null,
            'from_cache' => true,
        ], now()->addHour());

        Artisan::call('desk:check-operational-alerts');

        $this->assertSame(1, $admin->notifications()->where('type', ShiprocketLowBalanceNotification::class)->count());
        $this->assertSame(1, $admin->notifications()->where('type', LowStockAlertNotification::class)->count());
        $this->assertSame(1, $superAdmin->notifications()->where('type', ShiprocketLowBalanceNotification::class)->count());
        $this->assertSame(1, $superAdmin->notifications()->where('type', AcplLowBalanceNotification::class)->count());
        $this->assertSame(1, $shipra->notifications()->where('type', AcplLowBalanceNotification::class)->count());

        Artisan::call('desk:check-operational-alerts');

        $this->assertSame(1, $admin->notifications()->where('type', ShiprocketLowBalanceNotification::class)->count());
        $this->assertSame(1, $admin->notifications()->where('type', LowStockAlertNotification::class)->count());
    }

    public function test_shipra_blocks_leave_amendment_in_app(): void
    {
        $shipra = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN, 'shipra@radiumbox.com');
        $amendment = new LeaveRequestAmendment;
        $amendment->id = 1;

        $shipra->notify(new LeaveAmendmentSubmittedNotification($amendment));

        $this->assertSame(0, $shipra->fresh()->notifications()->count());
    }

    public function test_notification_sending_listener_blocks_database_channel(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);

        $agent->notify(new LateLoginGateNotification(
            'Allowed',
            'Allowed body',
            route('dashboard'),
            LateLoginGateInAppKind::LateLoginWarning,
        ));
        $this->assertSame(1, $agent->fresh()->notifications()->count());

        $incident = $this->incidentFor($agent);
        $agent->notify(new ServiceCaseAssignedNotification($incident, $agent));
        $this->assertSame(1, $agent->fresh()->notifications()->count());
    }

    private function userWithRole(string $role, ?string $email = null): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'email' => $email ?? fake()->unique()->safeEmail(),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function incidentFor(User $user): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'RD-P21-'.uniqid('', true),
            'serial_number' => 'SN-P21',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Policy test',
            'description' => 'Policy test.',
            'status' => 'open',
            'created_by' => $user->id,
        ]);
    }
}
