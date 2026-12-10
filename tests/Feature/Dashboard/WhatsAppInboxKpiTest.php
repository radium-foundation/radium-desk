<?php

namespace Tests\Feature\Dashboard;

use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class WhatsAppInboxKpiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Cache::flush();
        config(['whatsapp_cloud.inbox_not_before' => null]);

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
        ]);
    }

    public function test_dashboard_shows_whatsapp_kpi_card_linking_to_needs_reply_inbox(): void
    {
        Cache::flush();

        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        Order::query()->create([
            'order_id' => 'WA-KPI-1',
            'serial_number' => 'SN-KPI',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-KPI',
            'customer_name' => 'KPI Customer',
            'customer_email' => 'kpi@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.KPI1',
            'phone_number_id' => '100',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Needs reply',
            'media_status' => 'none',
            'created_at' => now()->subMinute(),
        ]);

        $widget = app(WhatsAppCloudInboxService::class)->dashboardWidget();
        $this->assertIsArray($widget);
        $this->assertSame(1, $widget['needs_attention']);

        $html = (string) $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('data-whatsapp-inbox-kpi', $html);
        $this->assertStringContainsString('WhatsApp', $html);
        $this->assertStringContainsString('needs_reply=1', $html);
        $this->assertStringContainsString('Others', $html);
        $this->assertStringNotContainsString('dashboard-whatsapp-inbox-kpi__hover-label">Unknown', $html);
    }

    public function test_dashboard_kpi_respects_inbox_not_before_cutoff(): void
    {
        Cache::flush();
        config(['whatsapp_cloud.inbox_not_before' => '2026-12-10 20:00:00']);
        app(WhatsAppCloudInboxService::class)->forgetNeedsReplyCountsCache();

        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        Order::query()->create([
            'order_id' => 'WA-KPI-CUT',
            'serial_number' => 'SN-KPI-CUT',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-KPI-CUT',
            'customer_name' => 'KPI Cutoff',
            'customer_email' => 'kpi-cut@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-10 19:00:00', config('app.timezone')));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.KPI_OLD',
            'phone_number_id' => '100',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Old KPI',
            'media_status' => 'none',
        ]);

        app(WhatsAppCloudInboxService::class)->forgetNeedsReplyCountsCache();
        $this->assertSame(0, app(WhatsAppCloudInboxService::class)->needsReplyCounts()['total']);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-10 21:00:00', config('app.timezone')));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.KPI_NEW',
            'phone_number_id' => '100',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'New KPI',
            'media_status' => 'none',
        ]);
        \Illuminate\Support\Carbon::setTestNow();

        app(WhatsAppCloudInboxService::class)->forgetNeedsReplyCountsCache();
        $widget = app(WhatsAppCloudInboxService::class)->dashboardWidget();
        $this->assertIsArray($widget);
        $this->assertSame(1, $widget['needs_attention']);
    }

    public function test_dashboard_kpi_excludes_outbound_only_auto_threads_from_needs_reply(): void
    {
        Cache::flush();

        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        Order::query()->create([
            'order_id' => 'WA-KPI-AUTO',
            'serial_number' => 'SN-KPI-AUTO',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-KPI-AUTO',
            'customer_name' => 'Auto KPI Cust',
            'customer_email' => 'kpi-auto@example.com',
            'customer_phone' => '9900011122',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.KPI_AUTO',
            'phone_number_id' => '100',
            'wa_id' => '919900011122',
            'customer_phone' => '9900011122',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'Outbound template only',
            'media_status' => 'none',
            'delivery_status' => 'delivered',
            'created_at' => now(),
        ]);

        $widget = app(WhatsAppCloudInboxService::class)->dashboardWidget();
        $this->assertIsArray($widget);
        $this->assertSame(0, $widget['needs_attention']);
    }
}