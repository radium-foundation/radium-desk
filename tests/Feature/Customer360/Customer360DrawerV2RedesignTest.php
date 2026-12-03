<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\InteraktMessageDirection;
use App\Models\Incident;
use App\Models\InteraktMessage;
use App\Models\Order;
use App\Models\Remark;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class Customer360DrawerV2RedesignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_service_drawer_uses_independent_cards_without_a_call_control(): void
    {
        $agent = User::factory()->create([
            'first_name' => 'Gaurav',
            'last_name' => 'Kumar',
            'name' => 'Gaurav Kumar',
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = $this->order($agent, 'RD-V2-SERVICE', 'Service Customer', '9123456711');
        $incident = $this->incident($agent, $order, 'Service v2');

        $this->notes($incident, $agent, 6);
        InteraktMessage::query()->create([
            'message_id' => 'wa-v2-customer',
            'customer_phone' => '9123456711',
            'direction' => InteraktMessageDirection::Incoming,
            'text' => 'Customer asked about the device',
            'sent_at' => Carbon::parse('2026-12-02 12:00:00'),
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        foreach (['product', 'payment', 'conversations', 'activity'] as $card) {
            $this->assertStringContainsString('data-c360-stitch-card="'.$card.'"', $html);
        }

        $this->assertStringNotContainsString('data-customer-360-tab="overview"', $html);
        $this->assertStringNotContainsString('data-c360-stitch-card="shipment"', $html);
        $this->assertStringNotContainsString('position: sticky', $html);
        $this->assertSame(1, substr_count($html, 'data-customer-360-close'));
        $this->assertStringNotContainsString('c360-ops-header-meta-label">Owner', $html);
        $this->assertStringContainsString('c360-stitch-owner', $html);
        $this->assertStringContainsString('bi-person', $html);
        $this->assertLessThan(
            strpos($html, 'data-c360-stitch-card="activity"'),
            strpos($html, 'data-c360-stitch-card="conversations"'),
        );
        $this->assertStringNotContainsString('data-c360-shortcut-action="call"', $html);
        $this->assertStringNotContainsString('>Call<', $html);
        $this->assertStringNotContainsString('c360-agent-avatar', $html);
        $this->assertStringNotContainsString('c360-agent-initials', $html);
        $this->assertStringContainsString('c360-ops-header-meta-item--agent', $html);
        $this->assertStringNotContainsString('c360-ops-header-meta-label">Owner', $html);
        $this->assertStringContainsString('c360-stitch-owner', $html);
        $this->assertStringContainsString('bi-person', $html);
        $this->assertStringContainsString('>Gaurav<', $html);
        $this->assertStringContainsString('data-c360-stitch-wallet', $html);
        $this->assertStringContainsString('data-c360-quick-more-toggle', $html);
        $this->assertStringContainsString('data-customer-360-close', $html);
        $this->assertStringContainsString('data-c360-whatsapp-open', $html);
        $this->assertStringContainsString('data-c360-email-open', $html);
        $this->assertStringContainsString('Customer asked about the device', $html);
        $this->assertStringContainsString('data-c360-v2-feed-attribution', $html);
        $this->assertStringContainsString('by Gaurav', $html);
        $this->assertStringContainsString('View all →', $html);
        $this->assertSame(3, substr_count($html, 'data-c360-v2-feed-extra'));
        $this->assertLessThan(
            strpos($html, 'Older note 1'),
            strpos($html, 'Newest note'),
        );
    }

    public function test_hardware_order_shows_the_shipment_card(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = $this->order($agent, 'RBP-V2-HW', 'Hardware Customer', '9123456712');
        $incident = $this->incident($agent, $order, 'Hardware v2');

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-c360-stitch-card="shipment"', $html);
        $this->assertStringNotContainsString('data-customer-360-section="device"', $html);
        $shipment = strpos($html, 'data-c360-stitch-card="shipment"');
        $conversations = strpos($html, 'data-c360-stitch-card="conversations"');
        $this->assertNotFalse($shipment);
        $this->assertNotFalse($conversations);
        $this->assertLessThan($conversations, $shipment);
    }

    private function order(User $agent, string $orderId, string $name, string $phone): Order
    {
        return Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'MFS 110 E3',
            'device_model' => 'MFS 110 E3',
            'customer_name' => $name,
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
    }

    private function incident(User $agent, Order $order, string $title): Incident
    {
        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => $title,
            'description' => $title,
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);
    }

    private function notes(Incident $incident, User $agent, int $count): void
    {
        foreach (range(1, $count) as $index) {
            $remark = Remark::query()->create([
                'user_id' => $agent->id,
                'remarkable_type' => $incident->getMorphClass(),
                'remarkable_id' => $incident->id,
                'body' => $index === $count ? 'Newest note' : 'Older note '.$index,
            ]);
            $remark->forceFill([
                'created_at' => Carbon::parse('2026-12-01 09:00:00')->addHours($index),
            ])->save();
        }
    }
}
