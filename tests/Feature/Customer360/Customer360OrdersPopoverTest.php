<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Customer360Service;
use App\Services\IncidentReferenceService;
use App\Support\AppDateFormatter;
use Database\Seeders\RolePermissionSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class Customer360OrdersPopoverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_orders_popover_lists_every_order_and_switches_the_other_cases(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $phone = '9811110004';
        $specs = [
            ['order_id' => 'RB2899', 'product' => 'MFS 110', 'days_ago' => 3, 'status' => IncidentStatus::Closed],
            ['order_id' => 'RB2900', 'product' => 'MSO L1', 'days_ago' => 2, 'status' => IncidentStatus::Resolved],
            ['order_id' => 'RB2901', 'product' => 'MSO E2', 'days_ago' => 1, 'status' => IncidentStatus::InProgress],
            ['order_id' => 'RB2902', 'product' => 'MSO E3', 'days_ago' => 0, 'status' => IncidentStatus::Open],
        ];

        $incidents = [];
        foreach ($specs as $spec) {
            $createdAt = Carbon::parse('2026-12-14 09:00:00', 'Asia/Kolkata')->subDays($spec['days_ago']);
            $order = Order::query()->create([
                'order_id' => $spec['order_id'],
                'serial_number' => 'SN-'.$spec['order_id'],
                'product_name' => $spec['product'],
                'device_model' => $spec['product'],
                'customer_name' => 'Four Order Buyer',
                'customer_phone' => $phone,
                'customer_email' => 'four-orders@example.com',
                'status' => 'active',
                'created_by' => $agent->id,
            ]);
            $order->forceFill([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();

            $incidents[$spec['order_id']] = Incident::query()->create([
                'order_id' => $order->id,
                'reference_no' => app(IncidentReferenceService::class)->generate(),
                'category' => 'General',
                'source' => IncidentSource::Call,
                'title' => $spec['order_id'].' case',
                'description' => $spec['order_id'].' case.',
                'status' => $spec['status'],
                'created_by' => $agent->id,
                'updated_by' => $agent->id,
                'assigned_to_user_id' => $agent->id,
            ]);
        }

        $current = $incidents['RB2902'];
        $this->actingAs($agent);

        $drawer = app(Customer360Service::class)->drawerData($current->fresh()->load('order'));
        $this->assertSame(4, (int) $drawer['totalOrdersCount']);
        $this->assertSame(0, (int) $drawer['customerOrdersOverflow']);
        $this->assertSame(
            ['RB2902', 'RB2901', 'RB2900', 'RB2899'],
            array_column($drawer['customerOrdersList'], 'order_id'),
        );
        $this->assertTrue($drawer['customerOrdersList'][0]['is_current']);
        $this->assertSame('MSO E3', $drawer['customerOrdersList'][0]['product_label']);
        $this->assertSame(
            AppDateFormatter::format(Carbon::parse('2026-12-14 09:00:00', 'Asia/Kolkata'), 'd M Y'),
            $drawer['customerOrdersList'][0]['order_date_label'],
        );
        $this->assertSame($current->id, $drawer['customerOrdersList'][0]['incident_id']);
        $this->assertSame($current->display_reference, $drawer['customerOrdersList'][0]['case_ref']);
        $this->assertSame('Open', $drawer['customerOrdersList'][0]['status_label']);
        $this->assertSame('Closed', $drawer['customerOrdersList'][3]['status_label']);

        $html = $this->get(route('dashboard.service-cases.customer-360', $current))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('title="Total Orders (4)"', $html);
        $this->assertStringContainsString('c360-icon-sup-badge--info">4<', $html);
        $this->assertStringContainsString('aria-label="Customer orders"', $html);
        $this->assertStringContainsString('role="menu"', $html);
        $this->assertStringContainsString('Open Full Timeline →', $html);
        $this->assertStringContainsString('data-c360-snapshot-action="open-timeline"', $html);
        $this->assertStringContainsString('data-timeline-filter="all"', $html);

        $xpath = $this->xpath($html);
        $ordersButton = $xpath->query('//button[contains(@class, "c360-header-shortcut--orders")]')->item(0);
        $this->assertNotNull($ordersButton);
        $this->assertSame('', $ordersButton->getAttribute('data-c360-snapshot-action'));
        $this->assertSame('menu', $ordersButton->getAttribute('aria-haspopup'));

        $popover = $xpath->query('//*[contains(@class, "c360-orders-popover") and @role="menu"]')->item(0);
        $this->assertNotNull($popover);
        $popoverText = $popover->textContent ?? '';
        foreach (['RB2902', 'RB2901', 'RB2900', 'RB2899', 'MSO E3', 'Current'] as $needle) {
            $this->assertStringContainsString($needle, $popoverText);
        }

        $switches = $xpath->query('.//*[@data-c360-switch-incident]', $popover);
        $this->assertSame(3, $switches->length);
        $switchIds = [];
        foreach ($switches as $switch) {
            $switchIds[] = (int) $switch->getAttribute('data-incident-id');
            $this->assertNotSame('', $switch->getAttribute('data-reference-label'));
        }
        sort($switchIds);
        $expected = [
            $incidents['RB2899']->id,
            $incidents['RB2900']->id,
            $incidents['RB2901']->id,
        ];
        sort($expected);
        $this->assertSame($expected, $switchIds);
        $this->assertNotContains($current->id, $switchIds);

        $currentRow = $xpath->query('.//*[contains(@class, "is-current")]', $popover)->item(0);
        $this->assertNotNull($currentRow);
        $this->assertStringContainsString('Current', $currentRow->textContent ?? '');
        $this->assertStringContainsString('RB2902', $currentRow->textContent ?? '');
    }

    public function test_orders_without_a_case_link_to_order_search(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $phone = '9811110005';

        $currentOrder = Order::query()->create([
            'order_id' => 'RB3001',
            'serial_number' => 'SN-RB3001',
            'product_name' => 'MSO E3',
            'device_model' => 'MSO E3',
            'customer_name' => 'Missing Case Buyer',
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
        $currentOrder->forceFill(['created_at' => now()])->save();

        $bareOrder = Order::query()->create([
            'order_id' => 'RB3000',
            'serial_number' => 'SN-RB3000',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Missing Case Buyer',
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
        $bareOrder->forceFill(['created_at' => now()->subDay()])->save();

        $incident = Incident::query()->create([
            'order_id' => $currentOrder->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Current case only',
            'description' => 'Current case only.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $xpath = $this->xpath($html);
        $popover = $xpath->query('//*[contains(@class, "c360-orders-popover") and @role="menu"]')->item(0);
        $this->assertNotNull($popover);
        $links = $xpath->query('.//a[contains(@class, "c360-orders-popover-item")]', $popover);
        $this->assertSame(1, $links->length);
        $href = $links->item(0)?->getAttribute('href') ?? '';
        $this->assertStringContainsString('/orders?', $href);
        $this->assertStringContainsString('order_id=RB3000', $href);
        $this->assertSame('_blank', $links->item(0)?->getAttribute('target'));
        $this->assertStringContainsString('No case', $links->item(0)?->textContent ?? '');
        $this->assertSame(0, $xpath->query('.//*[@data-c360-switch-incident]', $popover)->length);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }
}
