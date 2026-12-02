<?php

namespace Tests\Unit;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Support\Customer360\Customer360OverflowMenuPresenter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360OverflowMenuPresenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_build_orders_groups_and_places_close_case_last_with_divider(): void
    {
        [$agent, $incident, $order] = $this->createFixture(RolePermissionSeeder::ROLE_AGENT, IncidentStatus::Open);

        $menu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident,
            $agent,
            $order,
        );

        $labels = collect($menu['groups'])->pluck('label')->all();

        $this->assertContains('Case', $labels);
        $this->assertContains('Order & Appointments', $labels);
        $this->assertContains('Contact', $labels);
        $this->assertLessThan(
            array_search('Case', $labels, true),
            array_search('Contact', $labels, true),
        );

        $caseItems = collect($menu['groups'])->firstWhere('label', 'Case')['items'];
        $this->assertSame(
            ['Assign Engineer', 'Close Case', 'Refund'],
            collect($caseItems)->pluck('label')->all(),
        );
        $this->assertTrue((bool) ($caseItems[1]['dividerBefore'] ?? false));
        $this->assertTrue((bool) ($caseItems[1]['destructive'] ?? false));
        $this->assertTrue((bool) ($caseItems[2]['dividerBefore'] ?? false));
        $this->assertTrue((bool) ($caseItems[2]['destructive'] ?? false));
        $orderLabels = collect(
            collect($menu['groups'])->firstWhere('label', 'Order & Appointments')['items'],
        )->pluck('label')->all();

        $this->assertContains('Open Order', $orderLabels);
        $this->assertContains('Schedule Appointment', $orderLabels);
        $this->assertFalse(
            collect($menu['paletteActions'])->contains(fn (array $item): bool => $item['id'] === 'correct-customer'),
        );
        $this->assertFalse(
            collect($menu['paletteActions'])->contains(fn (array $item): bool => $item['id'] === 'open-case'),
        );
    }

    public function test_build_includes_escalate_when_user_can_escalate(): void
    {
        [$agent, $incident, $order] = $this->createFixture(RolePermissionSeeder::ROLE_AGENT, IncidentStatus::Open);

        $specialist = User::factory()->create([
            'email' => 'escalation-specialist@example.com',
            'is_active' => true,
        ]);
        $specialist->assignRole(RolePermissionSeeder::ROLE_ESCALATION_SPECIALIST);

        config([
            'service_case_assignment.escalation.level_1_email' => $specialist->email,
        ]);

        $menu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident->fresh(),
            $agent,
            $order,
        );

        $caseLabels = collect(
            collect($menu['groups'])->firstWhere('label', 'Case')['items'],
        )->pluck('label')->all();

        $this->assertContains('Escalate', $caseLabels);

        $escalate = collect(collect($menu['groups'])->firstWhere('label', 'Case')['items'])
            ->firstWhere('id', 'escalate-case');

        $this->assertSame('escalate', $escalate['workspaceActionType'] ?? null);
        $this->assertSame('warning', $escalate['accent'] ?? null);
    }

    public function test_build_includes_reopen_case_when_closed(): void
    {
        [$admin, $incident, $order] = $this->createFixture(RolePermissionSeeder::ROLE_ADMIN, IncidentStatus::Closed);

        $menu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident,
            $admin,
            $order,
        );

        $caseLabels = collect(
            collect($menu['groups'])->firstWhere('label', 'Case')['items'],
        )->pluck('label')->all();

        $this->assertSame(['Reopen Case', 'Refund'], $caseLabels);
        $this->assertNotContains('Close Case', $caseLabels);

        $orderLabels = collect(
            collect($menu['groups'])->firstWhere('label', 'Order & Appointments')['items'],
        )->pluck('label')->all();

        $this->assertContains('Open Case', $orderLabels);
        $this->assertNotContains('Close Case', $orderLabels);
    }

    public function test_build_includes_refund_workspace_trigger_when_user_can_create_refunds(): void
    {
        [$admin, $incident, $order] = $this->createFixture(RolePermissionSeeder::ROLE_ADMIN, IncidentStatus::Open);

        $menu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident,
            $admin,
            $order,
        );

        $caseItems = collect($menu['groups'])->firstWhere('label', 'Case')['items'];
        $refund = collect($caseItems)->firstWhere('id', 'refund');

        $this->assertNotNull($refund);
        $this->assertSame('Refund', $refund['label']);
        $this->assertSame('trigger', $refund['type']);
        $this->assertSame('refund-request', $refund['trigger']);
        $this->assertTrue((bool) ($refund['destructive'] ?? false));
        $this->assertFalse(collect($menu['groups'])->contains('label', 'Finance'));
    }

    public function test_build_includes_schedule_appointment_in_appointments_group(): void
    {
        [$admin, $incident, $order] = $this->createFixture(RolePermissionSeeder::ROLE_ADMIN, IncidentStatus::Open);

        $menu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident,
            $admin,
            $order,
        );

        $appointmentLabels = collect(
            collect($menu['groups'])->firstWhere('label', 'Order & Appointments')['items'],
        )->pluck('label')->all();

        $this->assertContains('Schedule Appointment', $appointmentLabels);
    }

    public function test_related_group_includes_fulfilment_shipment_when_resolvable(): void
    {
        [$admin, $incident, $order] = $this->createFixture(RolePermissionSeeder::ROLE_ADMIN, IncidentStatus::Open);
        $order->forceFill(['order_id' => 'RDE902101'])->save();
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-RDE902101',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => 'RDE902101',
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:RDE902101',
            'payload_hash' => hash('sha256', 'RDE902101'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);
        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => 'RDE902101',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::Ingested,
            'support_order_id' => $order->id,
            'ingested_at' => now(),
        ]);

        $menu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident->fresh('order'),
            $admin,
            $order->fresh(),
        );

        $related = collect(collect($menu['groups'])->firstWhere('label', 'Order & Appointments')['items']);
        $fulfilmentItem = $related->firstWhere('id', 'open-hardware-fulfilment');

        $this->assertContains('Open Order', $related->pluck('label')->all());
        $this->assertContains('View fulfilment', $related->pluck('label')->all());
        $this->assertSame('hardware-fulfilment', $related->firstWhere('id', 'view-hardware-fulfilment')['anchor'] ?? null);
        $this->assertNotNull($fulfilmentItem);
        $this->assertSame('Open Fulfilment', $fulfilmentItem['label']);
        $this->assertSame(
            route('inventory.hardware-fulfilments.show', $fulfilment),
            $fulfilmentItem['href'],
        );

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agentMenu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident->fresh('order'),
            $agent,
            $order->fresh(),
        );
        $agentRelated = collect(collect($agentMenu['groups'])->firstWhere('label', 'Order & Appointments')['items']);

        $this->assertNull($agentRelated->firstWhere('id', 'open-hardware-fulfilment'));
    }

    /**
     * @return array{0: User, 1: Incident, 2: Order}
     */
    private function createFixture(string $role, IncidentStatus $status): array
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        $order = Order::query()->create([
            'order_id' => 'RD-OVERFLOW-'.uniqid(),
            'serial_number' => 'SN-OVERFLOW',
            'serial_entered_at' => now(),
            'serial_entered_by_user_id' => $user->id,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Overflow Customer',
            'customer_email' => 'overflow@example.com',
            'customer_phone' => '9123456783',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Overflow menu case',
            'description' => 'Overflow menu case.',
            'status' => $status,
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'assigned_to_user_id' => $user->id,
        ]);

        return [$user, $incident, $order];
    }
}
