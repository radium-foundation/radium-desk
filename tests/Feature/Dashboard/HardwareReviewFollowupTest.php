<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareReviewFollowupStatus;
use App\Enums\HardwareReviewOutcome;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareReviewFollowup;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HardwareReviewFollowupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_claim_is_atomic_and_caps_each_agent_at_five_per_ist_day(): void
    {
        $priya = $this->user('Agent Priya', RolePermissionSeeder::ROLE_AGENT);
        $arun = $this->user('Agent Arun', RolePermissionSeeder::ROLE_AGENT);
        $first = $this->hardwareOrder('RDE400101');

        $this->actingAs($priya)
            ->postJson(route('dashboard.hardware.review.claim', $first))
            ->assertOk()
            ->assertJsonPath('message', 'Claimed by Agent Priya');

        $this->actingAs($arun)
            ->postJson(route('dashboard.hardware.review.claim', $first))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Already claimed by Agent Priya');

        $this->assertSame(1, HardwareReviewFollowup::query()->count());

        foreach (range(1, 5) as $index) {
            $older = $this->hardwareOrder('RDE40019'.$index);
            HardwareReviewFollowup::query()->create([
                'hardware_fulfilment_id' => $older->id,
                'order_id' => $older->support_order_id,
                'claimed_by' => $priya->id,
                'claimed_at' => now()->subDay(),
                'claimed_date_ist' => now()->subDay()->toDateString(),
                'status' => HardwareReviewFollowupStatus::Claimed,
            ]);
        }

        $second = $this->hardwareOrder('RDE400102');
        $this->actingAs($priya)
            ->postJson(route('dashboard.hardware.review.claim', $second))
            ->assertOk();

        foreach (range(1, 3) as $index) {
            $this->actingAs($priya)
                ->postJson(route('dashboard.hardware.review.claim', $this->hardwareOrder('RDE40011'.$index)))
                ->assertOk();
        }

        $blocked = $this->hardwareOrder('RDE400106');
        $this->actingAs($priya)
            ->postJson(route('dashboard.hardware.review.claim', $blocked))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Daily claim limit of 5 orders reached');

        $html = (string) $this->actingAs($priya)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE400101']))
            ->assertOk()
            ->json('rows_html');

        $this->assertStringContainsString('data-hardware-review-owner', $html);
        $this->assertStringContainsString('Claimed · Agent Priya', $html);
        $this->assertStringContainsString('title="Claimed by Agent Priya"', $html);
        $this->assertStringNotContainsString('data-hardware-view', $html);
        $this->assertStringNotContainsString('>View<', $html);
        $this->assertStringNotContainsString('data-hardware-review-claim', $html);
        $this->assertStringNotContainsString('data-hardware-review-dismiss', $html);
        $this->assertStringNotContainsString('name="outcome"', $html);
        $this->assertStringNotContainsString('data-hardware-review-release', $html);
        $this->assertStringNotContainsString('data-hardware-review-reassign', $html);
    }

    public function test_admin_can_dismiss_release_and_reassign_while_agents_are_forbidden(): void
    {
        $agent = $this->user('Agent Priya', RolePermissionSeeder::ROLE_AGENT);
        $other = $this->user('Agent Arun', RolePermissionSeeder::ROLE_AGENT);
        $admin = $this->user('Admin Meera', RolePermissionSeeder::ROLE_ADMIN);
        $superadmin = $this->user('Super Admin', RolePermissionSeeder::ROLE_SUPERADMIN);
        $operations = $this->user('Ops Lead', RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        $fulfilment = $this->hardwareOrder('RDE400201');

        $this->actingAs($agent)
            ->postJson(route('dashboard.hardware.review.claim', $fulfilment))
            ->assertOk();

        foreach ([$agent, $operations] as $forbidden) {
            $this->actingAs($forbidden)
                ->postJson(route('dashboard.hardware.review.dismiss', $fulfilment), [
                    'outcome' => HardwareReviewOutcome::ReviewTaken->value,
                    'notes' => 'Called today',
                ])
                ->assertForbidden();

            $this->actingAs($forbidden)
                ->postJson(route('dashboard.hardware.review.release', $fulfilment))
                ->assertForbidden();

            $this->actingAs($forbidden)
                ->postJson(route('dashboard.hardware.review.reassign', $fulfilment), [
                    'assignee_id' => $other->id,
                ])
                ->assertForbidden();
        }

        $this->actingAs($admin)
            ->postJson(route('dashboard.hardware.review.reassign', $fulfilment), [
                'assignee_id' => $other->id,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Claimed by Agent Arun');

        $reassigned = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE400201']))
            ->assertOk()
            ->json('rows_html');
        $this->assertStringContainsString('title="Claimed by Agent Arun"', $reassigned);
        $this->assertStringContainsString('Claimed · Agent Arun', $reassigned);
        $this->assertStringNotContainsString('data-hardware-review-dismiss', $reassigned);
        $this->assertStringNotContainsString('data-hardware-review-release', $reassigned);
        $this->assertStringNotContainsString('data-hardware-review-reassign', $reassigned);
        $this->assertStringNotContainsString('5★ Review Taken', $reassigned);
        $this->assertStringNotContainsString('name="outcome"', $reassigned);

        $this->actingAs($superadmin)
            ->postJson(route('dashboard.hardware.review.release', $fulfilment))
            ->assertOk();

        $this->assertNull(HardwareReviewFollowup::query()->where('hardware_fulfilment_id', $fulfilment->id)->first());

        $released = (string) $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE400201']))
            ->assertOk()
            ->json('rows_html');
        $this->assertStringContainsString('data-hardware-review-claim', $released);
        $this->assertStringNotContainsString('data-hardware-review-owner', $released);

        $this->actingAs($agent)
            ->postJson(route('dashboard.hardware.review.claim', $fulfilment))
            ->assertOk();

        $this->actingAs($admin)
            ->postJson(route('dashboard.hardware.review.dismiss', $fulfilment), [
                'outcome' => HardwareReviewOutcome::ReviewTaken->value,
                'notes' => 'Review taken',
            ])
            ->assertOk();

        $audit = HardwareReviewFollowup::query()->where('hardware_fulfilment_id', $fulfilment->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame(HardwareReviewFollowupStatus::Dismissed, $audit->status);
        $this->assertSame(HardwareReviewOutcome::ReviewTaken, $audit->outcome);
        $this->assertSame($agent->id, (int) $audit->claimed_by);
        $this->assertSame($admin->id, (int) $audit->dismissed_by);
        $this->assertNotNull($audit->dismissed_at);
        $this->assertSame('Review taken', $audit->notes);

        $afterDismiss = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE400201']))
            ->assertOk()
            ->json('rows_html');
        $this->assertStringNotContainsString('RDE400201', $afterDismiss);
    }

    public function test_customer_360_shows_only_the_review_owner_pill(): void
    {
        $agent = $this->user('Agent Priya', RolePermissionSeeder::ROLE_AGENT);
        [$fulfilment, $incident] = $this->hardwareIncident($agent, 'RDE400301');

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-c360-review-owner', false)
            ->assertSee('Review Owner · Unclaimed', false)
            ->assertSee('data-hardware-review-claim', false)
            ->assertDontSee('data-c360-shipment-journey', false)
            ->assertDontSee('Warehouse Steps', false)
            ->assertSee('Shipment details', false)
            ->assertSee('data-customer-360-timeline-tab', false)
            ->assertDontSee('Shipment Journey', false)
            ->assertDontSee('data-c360-review-done', false)
            ->assertDontSee('data-hardware-review-dismiss', false)
            ->assertDontSee('data-hardware-review-release', false)
            ->assertDontSee('data-hardware-review-reassign', false)
            ->assertDontSee('data-c360-review-notes', false)
            ->assertDontSee('name="review_notes"', false);

        $this->actingAs($agent)
            ->postJson(route('dashboard.hardware.review.claim', $fulfilment))
            ->assertOk();

        $claimed = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Review Owner · Agent', false)
            ->assertSee('Shipment details', false)
            ->assertDontSee('Review Owner: Claimed by Agent Priya', false)
            ->assertDontSee('Ordered', false)
            ->assertDontSee('Shipment Journey', false)
            ->assertSee('data-customer-360-timeline-tab', false)
            ->assertDontSee('data-c360-review-done', false)
            ->assertDontSee('data-hardware-review-dismiss', false)
            ->assertDontSee('data-c360-review-notes', false)
            ->assertDontSee('name="review_notes"', false);

        $this->assertSame(1, substr_count($claimed->getContent(), 'data-c360-review-owner'));
    }

    public function test_customer_360_admin_review_controls_stay_inside_shipment_details(): void
    {
        $agent = $this->user('Agent Priya', RolePermissionSeeder::ROLE_AGENT);
        $other = $this->user('Agent Arun', RolePermissionSeeder::ROLE_AGENT);
        $admin = $this->user('Admin Meera', RolePermissionSeeder::ROLE_ADMIN);
        $superadmin = $this->user('Super Admin', RolePermissionSeeder::ROLE_SUPERADMIN);
        $operations = $this->user('Ops Lead', RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        [$fulfilment, $incident] = $this->hardwareIncident($agent, 'RDE400311');

        $this->actingAs($agent)
            ->postJson(route('dashboard.hardware.review.claim', $fulfilment))
            ->assertOk();

        $adminHtml = $this->actingAs($admin)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Shipment details', false)
            ->assertDontSee('data-c360-shipment-journey', false)
            ->assertDontSee('Warehouse Steps', false)
            ->assertSee('Review Owner · Agent', false)
            ->assertSee('data-c360-review-done', false)
            ->assertSee('Mark Review Done', false)
            ->assertSee('>Done</summary>', false)
            ->assertSee('data-hardware-review-release', false)
            ->assertSee('>Release</button>', false)
            ->assertSee('c360-review-agent', false)
            ->assertSee('>Reassign</button>', false)
            ->assertSee('Confirm review done', false)
            ->assertSee('5★ Review Taken', false)
            ->assertSee('name="outcome"', false)
            ->assertSee('name="notes"', false)
            ->assertSee('data-hardware-review-release', false)
            ->assertSee('data-hardware-review-reassign', false)
            ->assertSee('Agent Arun', false)
            ->assertDontSee('Shipment Journey', false)
            ->getContent();

        $this->assertSame(0, substr_count($adminHtml, 'data-c360-shipment-journey'));
        $this->assertSame(1, substr_count($adminHtml, 'data-c360-review-followup'));
        $this->assertSame(1, substr_count($adminHtml, 'Shipment details'));

        $superHtml = $this->actingAs($superadmin)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('data-c360-review-done', $superHtml);
        $this->assertStringContainsString('data-hardware-review-release', $superHtml);
        $this->assertStringContainsString('data-hardware-review-reassign', $superHtml);

        foreach ([$agent, $operations] as $forbidden) {
            $html = $this->actingAs($forbidden)
                ->get(route('dashboard.service-cases.customer-360', $incident))
                ->assertOk()
                ->getContent();
            $this->assertStringNotContainsString('data-c360-review-done', $html);
            $this->assertStringNotContainsString('data-hardware-review-dismiss', $html);
            $this->assertStringNotContainsString('data-hardware-review-release', $html);
            $this->assertStringNotContainsString('data-hardware-review-reassign', $html);

            $this->actingAs($forbidden)
                ->postJson(route('dashboard.hardware.review.dismiss', $fulfilment), [
                    'outcome' => HardwareReviewOutcome::ReviewTaken->value,
                ])
                ->assertForbidden();
            $this->actingAs($forbidden)
                ->postJson(route('dashboard.hardware.review.release', $fulfilment))
                ->assertForbidden();
            $this->actingAs($forbidden)
                ->postJson(route('dashboard.hardware.review.reassign', $fulfilment), [
                    'assignee_id' => $other->id,
                ])
                ->assertForbidden();
        }
    }

    public function test_hardware_orders_kpi_counts_todays_hardware_orders(): void
    {
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
        $admin = $this->user('Admin Meera', RolePermissionSeeder::ROLE_ADMIN);
        $today = $this->hardwareOrder('RDE400401', now());
        $yesterday = $this->hardwareOrder('RDE400402', now()->subDay());
        $yesterday->forceFill([
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ])->save();
        $today->forceFill([
            'created_at' => now(),
            'updated_at' => now(),
        ])->save();

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.stuck-summary'))
            ->assertOk()
            ->assertJsonPath('summary.today_total', 1);

        $html = (string) $response->json('html');
        $this->assertStringContainsString('Hardware Orders', $html);
        $this->assertStringNotContainsString('Hardware Stuck Orders', $html);
        $this->assertStringContainsString('>1<', $html);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Hardware Orders', false)
            ->assertDontSee('Hardware Stuck Orders', false);
    }

    private function user(string $name, string $role): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'name' => $name,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function hardwareOrder(string $orderId, ?Carbon $createdAt = null): HardwareFulfilment
    {
        $createdAt ??= Carbon::parse('2026-12-07 10:00:00', 'Asia/Kolkata');
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Review Buyer',
            'customer_phone' => '9811100000',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'statutory:p40:claim:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'ordered_at' => $createdAt,
            'received_at' => $createdAt,
            'support_order_id' => $order->id,
            'customer_name' => 'Review Buyer',
            'customer_phone' => '9811100000',
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::ReadyForFulfilment,
            'support_order_id' => $order->id,
            'ingested_at' => $createdAt,
        ]);
        $fulfilment->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware review',
            'description' => 'Hardware review.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        return $fulfilment->fresh();
    }

    /**
     * @return array{0: HardwareFulfilment, 1: Incident}
     */
    private function hardwareIncident(User $agent, string $orderId): array
    {
        $fulfilment = $this->hardwareOrder($orderId);
        $order = Order::query()->findOrFail($fulfilment->support_order_id);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware review',
            'description' => 'Hardware review.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        return [$fulfilment, $incident];
    }
}
