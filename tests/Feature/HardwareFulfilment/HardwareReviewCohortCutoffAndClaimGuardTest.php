<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareReviewFollowupStatus;
use App\Enums\HardwareWorkspaceFilter;
use App\Enums\HardwareWorkspaceScope;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareReviewFollowup;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\ChannelIngest\Data\ChannelOrderIngestRequest;
use App\Services\ChannelIngest\Data\ChannelOrderLineDraft;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareNeedsActionSqlQuery;
use App\Services\HardwareFulfilment\HardwareReviewCohort;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HardwareReviewCohortCutoffAndClaimGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_pre_dec_7_ordered_at_is_excluded_from_review_even_when_ingested_later(): void
    {
        $legacy = $this->fulfilment(
            'RDE215943',
            orderedAt: '2026-04-15 10:00:00',
            createdAt: '2026-12-07 09:00:00',
        );
        $current = $this->fulfilment(
            'RDE360301',
            orderedAt: '2026-12-07 10:00:00',
            createdAt: '2026-12-07 10:30:00',
            withSupportCase: true,
        );

        $this->assertFalse(HardwareReviewCohort::contains($legacy->fresh()));
        $this->assertTrue(HardwareReviewCohort::contains($current->fresh()));

        $scoped = HardwareFulfilment::query();
        HardwareReviewCohort::apply($scoped);
        $sql = $scoped->toSql();
        $this->assertStringContainsString('hardware_fulfilments', $sql);
        $this->assertStringContainsString('created_at', $sql);
        $this->assertStringContainsString('commerce_orders', $sql);
        $this->assertStringContainsString('ordered_at', $sql);
        $this->assertStringNotContainsString('join', strtolower($sql));
        $this->assertSame('hardware_fulfilments', $scoped->getQuery()->from);
        $this->assertNull($scoped->getQuery()->joins);
        $this->assertSame(
            2,
            count(array_filter(
                $scoped->getBindings(),
                static fn (mixed $binding): bool => $binding === HardwareReviewCohort::sqlBound(),
            )),
        );
        $this->assertSame([$current->id], $scoped->pluck('hardware_fulfilments.id')->all());

        $from = Carbon::parse('2026-12-01 00:00:00', 'Asia/Kolkata');
        $to = Carbon::parse('2026-12-31 23:59:59', 'Asia/Kolkata');
        $needsAction = app(HardwareNeedsActionSqlQuery::class);
        $counts = $needsAction->filterCounts($from, $to);
        $page = $needsAction->page(
            HardwareWorkspaceScope::Active,
            HardwareWorkspaceFilter::Review,
            $from,
            $to,
            '',
            1,
            50,
        );

        $this->assertSame(1, $counts[HardwareWorkspaceFilter::Review->value]);
        $this->assertSame([$current->id], $page['fulfilment_ids']);
        $this->assertSame(1, $page['total']);
        $this->assertNotContains($legacy->id, $page['fulfilment_ids']);
    }

    public function test_pre_sep_5_ordered_at_rde_does_not_open_a_fulfilment_record(): void
    {
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-RDE215943',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => 'RDE215943',
            'idempotency_key' => 'statutory:cutoff:RDE215943',
            'payload_hash' => hash('sha256', 'RDE215943'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => false,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'ordered_at' => Carbon::parse('2026-04-15 10:00:00', 'Asia/Kolkata'),
            'received_at' => Carbon::parse('2026-12-07 09:00:00', 'Asia/Kolkata'),
        ]);

        $handoff = $this->boxRequest('RDE215943');
        $this->assertFalse(HardwareFulfilmentEligibility::shouldOpenRecord($handoff));
        $this->assertFalse(HardwareFulfilmentEligibility::shouldOpenRecord($handoff, $commerce));
        $this->assertFalse(HardwareFulfilmentEligibility::shouldOpenRecord(
            $this->boxRequest('RDE900701', '2026-04-15 10:00:00'),
        ));
        $this->assertTrue(HardwareFulfilmentEligibility::shouldOpenRecord(
            $this->boxRequest('RDE900705', '2026-09-05 00:00:00'),
        ));
        $this->assertSame(0, HardwareFulfilment::query()->count());
    }

    public function test_review_row_without_support_case_is_not_claimable_or_clickable(): void
    {
        $agent = $this->user('Agent Priya', RolePermissionSeeder::ROLE_AGENT);
        $admin = $this->user('Admin Meera', RolePermissionSeeder::ROLE_ADMIN);
        $fulfilment = $this->fulfilment(
            'RDE360401',
            orderedAt: '2026-12-07 11:00:00',
            createdAt: '2026-12-07 11:30:00',
        );

        $this->assertNull(
            Incident::query()->where('order_id', $fulfilment->support_order_id)->first(),
        );

        $html = (string) $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE360401']))
            ->assertOk()
            ->json('rows_html');

        $this->assertStringContainsString('RDE360401', $html);
        $this->assertStringNotContainsString('dashboard-case-row--clickable', $html);
        $this->assertStringNotContainsString('data-incident-id=', $html);
        $this->assertStringNotContainsString('data-hardware-review-claim', $html);
        $this->assertStringNotContainsString('>Claim<', $html);

        $this->actingAs($agent)
            ->postJson(route('dashboard.hardware.review.claim', $fulfilment))
            ->assertStatus(422)
            ->assertJsonPath('message', 'This order has no linked Support Case, so it cannot be claimed.');

        $this->assertSame(0, HardwareReviewFollowup::query()->count());

        HardwareReviewFollowup::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'order_id' => $fulfilment->support_order_id,
            'claimed_by' => $agent->id,
            'claimed_at' => Carbon::parse('2026-12-07 12:00:00', 'Asia/Kolkata'),
            'claimed_date_ist' => '2026-12-07',
            'status' => HardwareReviewFollowupStatus::Claimed,
        ]);

        $agentHtml = (string) $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE360401']))
            ->assertOk()
            ->json('rows_html');
        $this->assertStringContainsString('Claimed · Agent Priya', $agentHtml);
        $this->assertStringNotContainsString('dashboard-case-row--clickable', $agentHtml);
        $this->assertStringNotContainsString('data-hardware-review-claim', $agentHtml);
        $this->assertStringNotContainsString('data-hardware-review-release', $agentHtml);

        $adminHtml = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE360401']))
            ->assertOk()
            ->json('rows_html');
        $this->assertStringContainsString('Claimed · Agent Priya', $adminHtml);
        $this->assertStringContainsString('data-hardware-review-release', $adminHtml);
        $this->assertStringContainsString('>Release<', $adminHtml);
        $this->assertStringNotContainsString('dashboard-case-row--clickable', $adminHtml);
        $this->assertStringNotContainsString('data-hardware-review-claim', $adminHtml);

        $this->actingAs($admin)
            ->postJson(route('dashboard.hardware.review.release', $fulfilment))
            ->assertOk();

        $this->assertNull(HardwareReviewFollowup::query()->where('hardware_fulfilment_id', $fulfilment->id)->first());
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

    private function fulfilment(
        string $sourceId,
        string $orderedAt,
        string $createdAt,
        bool $withSupportCase = false,
    ): HardwareFulfilment {
        $created = Carbon::parse($createdAt, 'Asia/Kolkata');
        $ordered = Carbon::parse($orderedAt, 'Asia/Kolkata');
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Review Buyer',
            'customer_phone' => '9811100000',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:review-cohort:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'ordered_at' => $ordered,
            'received_at' => $created,
            'support_order_id' => $order->id,
            'customer_name' => 'Review Buyer',
            'customer_phone' => '9811100000',
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::ReadyForFulfilment,
            'support_order_id' => $order->id,
            'ingested_at' => $created,
        ]);
        $fulfilment->forceFill([
            'created_at' => $created,
            'updated_at' => $created,
        ])->save();

        if ($withSupportCase) {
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
        }

        return $fulfilment->fresh();
    }

    private function boxRequest(string $sourceId, ?string $orderedAt = null): ChannelOrderIngestRequest
    {
        return new ChannelOrderIngestRequest(
            channel: StatutoryInvoiceChannel::RadiumBoxCom,
            sourceType: StatutoryInvoiceSourceType::CommerceOrder,
            sourceId: $sourceId,
            lines: [new ChannelOrderLineDraft(
                description: 'Mantra MFS110 L1',
                qty: 1,
                unitPrice: 118,
                sku: '946',
                shippingLineKind: HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND,
                requiresShipping: true,
                modelId: 946,
            )],
            paymentStatus: 'paid',
            currency: 'INR',
            orderedAt: $orderedAt,
        );
    }
}
