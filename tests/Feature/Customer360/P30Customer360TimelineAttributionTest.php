<?php

namespace Tests\Feature\Customer360;

use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\CommerceOrderStatus;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\TimelineEventType;
use App\Mail\StatutoryInvoiceMail;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\StatutoryInvoice\StatutoryInvoiceService;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use App\Services\Timeline\BusinessTimelineComposer;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class P30Customer360TimelineAttributionTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private StatutoryInvoiceService $invoices;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-07 18:28:19');
        Storage::fake('local');
        Mail::fake();
        config([
            'mail.enabled' => true,
            'ira.business_timeline.enabled' => true,
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'channel_ingest.auto_issue_invoice' => false,
        ]);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();

        $this->invoices = app(StatutoryInvoiceService::class);
        $this->agent = User::factory()->create(['name' => 'Ravi Agent', 'is_active' => true]);
        $this->agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_successful_statutory_invoice_email_writes_masked_audit_and_timeline_milestone(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-P30-INV', 'customer@example.com');

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.email', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(StatutoryInvoiceMail::class);

        $audit = AuditLog::query()
            ->where('event', StatutoryInvoiceShareAuditTrail::EVENT_EMAIL_SENT)
            ->where('auditable_id', $incident->id)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($this->agent->id, $audit->user_id);
        $this->assertSame($invoice->id, $audit->new_values['invoice_id']);
        $this->assertSame((string) $invoice->invoice_number, $audit->new_values['invoice_number']);
        $this->assertSame('***@example.com', $audit->new_values['recipient']);
        $this->assertStringNotContainsString('customer@example.com', json_encode($audit->new_values));

        $viewModel = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());

        $match = $viewModel->items()->first(
            fn ($item) => str_contains($item->title, 'Emailed invoice')
                && str_contains($item->title, (string) $invoice->invoice_number),
        );

        $this->assertNotNull($match);
        $this->assertStringContainsString('Ravi', $match->title);
        $this->assertTrue($match->matchesFilter('messages_calls'));
        $this->assertSame(1, $viewModel->items()->filter(
            fn ($item) => str_contains($item->title, (string) $invoice->invoice_number)
                && str_contains($item->title, 'Emailed invoice'),
        )->count());
    }

    public function test_failed_invoice_email_does_not_create_success_audit(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-P30-INV-FAIL', 'fail@example.com');
        config(['mail.enabled' => false]);

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.email', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertStatus(422);

        $this->assertSame(0, AuditLog::query()->where('event', StatutoryInvoiceShareAuditTrail::EVENT_EMAIL_SENT)->count());
    }

    public function test_closure_duplicate_audit_event_collapses_to_single_milestone(): void
    {
        $audit = AuditLog::query()->create([
            'user_id' => $this->agent->id,
            'event' => 'service_case.status_changed',
            'auditable_type' => (new Incident)->getMorphClass(),
            'auditable_id' => 1,
            'old_values' => ['status' => IncidentStatus::Open->value],
            'new_values' => ['status' => IncidentStatus::Closed->value],
            'created_at' => now(),
        ]);

        $events = collect([
            new TimelineEvent(
                type: TimelineEventType::ServiceCaseClosed,
                occurredAt: now(),
                title: 'Incident closed',
                actor: new TimelineActor($this->agent->name),
                dedupeKey: "incident-status:{$audit->id}",
            ),
            new TimelineEvent(
                type: TimelineEventType::AuditEvent,
                occurredAt: now(),
                title: 'Incident closed',
                actor: new TimelineActor($this->agent->name),
                dedupeKey: "audit:{$audit->id}",
            ),
        ]);

        $viewModel = app(BusinessTimelineComposer::class)->compose($events);

        $closures = $viewModel->items()->filter(fn ($item) => str_contains($item->title, 'Case closed'));

        $this->assertSame(1, $closures->count());
        $this->assertStringContainsString('Ravi Agent', $closures->first()->title);
        $this->assertCount(2, $closures->first()->rawEvents);
    }

    public function test_close_reopen_close_produces_two_closure_milestones(): void
    {
        $first = AuditLog::query()->create([
            'user_id' => $this->agent->id,
            'event' => 'service_case.status_changed',
            'auditable_type' => (new Incident)->getMorphClass(),
            'auditable_id' => 1,
            'new_values' => ['status' => IncidentStatus::Closed->value],
            'created_at' => now()->subHour(),
        ]);
        $second = AuditLog::query()->create([
            'user_id' => $this->agent->id,
            'event' => 'service_case.status_changed',
            'auditable_type' => (new Incident)->getMorphClass(),
            'auditable_id' => 1,
            'new_values' => ['status' => IncidentStatus::Closed->value],
            'created_at' => now(),
        ]);

        $events = collect([
            new TimelineEvent(
                type: TimelineEventType::ServiceCaseClosed,
                occurredAt: $second->created_at,
                title: 'Incident closed',
                actor: new TimelineActor($this->agent->name),
                dedupeKey: "incident-status:{$second->id}",
            ),
            new TimelineEvent(
                type: TimelineEventType::ServiceCaseClosed,
                occurredAt: $first->created_at,
                title: 'Incident closed',
                actor: new TimelineActor($this->agent->name),
                dedupeKey: "incident-status:{$first->id}",
            ),
        ]);

        $viewModel = app(BusinessTimelineComposer::class)->compose($events);

        $this->assertSame(2, $viewModel->items()->filter(fn ($item) => str_contains($item->title, 'Case closed'))->count());
    }

    public function test_low_value_system_updates_still_cluster(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 18:00:00', 'Asia/Kolkata'));

        $events = collect(range(1, 3))->map(fn (int $i) => new TimelineEvent(
            type: TimelineEventType::AuditEvent,
            occurredAt: now()->subMinutes($i),
            title: "Field sync {$i}",
            actor: new TimelineActor('System'),
            dedupeKey: "audit:sys:{$i}",
        ));

        $viewModel = app(BusinessTimelineComposer::class)->compose($events);

        $this->assertSame(1, $viewModel->totalCount);
        $this->assertStringContainsString('system updates', strtolower($viewModel->items()->first()->title));
    }

    public function test_refund_and_invoice_email_milestones_are_not_clustered_as_system_updates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 18:00:00', 'Asia/Kolkata'));

        $events = collect([
            new TimelineEvent(
                type: TimelineEventType::OutgoingEmail,
                occurredAt: now()->subMinutes(5),
                title: 'Statutory invoice emailed',
                actor: new TimelineActor('Ravi Agent'),
                dedupeKey: 'statutory-invoice-email:101',
                summary: 'INV-1001',
                summaryFields: [['label' => 'Invoice', 'value' => 'INV-1001']],
                filterTags: ['notifications'],
            ),
            new TimelineEvent(
                type: TimelineEventType::AuditEvent,
                occurredAt: now()->subMinutes(10),
                title: 'Refund completed',
                actor: new TimelineActor('Shipra Refund'),
                dedupeKey: 'audit:refund:201',
            ),
            new TimelineEvent(
                type: TimelineEventType::AuditEvent,
                occurredAt: now()->subMinutes(15),
                title: 'Device model sync',
                actor: new TimelineActor('System'),
                dedupeKey: 'audit:sys:301',
            ),
            new TimelineEvent(
                type: TimelineEventType::AuditEvent,
                occurredAt: now()->subMinutes(20),
                title: 'Provider sync',
                actor: new TimelineActor('System'),
                dedupeKey: 'audit:sys:302',
            ),
        ]);

        $viewModel = app(BusinessTimelineComposer::class)->compose($events);

        $this->assertSame(3, $viewModel->totalCount);
        $this->assertTrue($viewModel->items()->contains(fn ($item) => str_contains($item->title, 'Emailed invoice INV-1001')));
        $this->assertTrue($viewModel->items()->contains(fn ($item) => str_contains($item->title, 'Refund completed')));
    }

    public function test_timeline_actor_resolution_uses_single_user_query_pattern(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-P30-N1', 'n1@example.com');

        DB::enableQueryLog();

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.email', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query');
        $userSelects = $queries->filter(fn (string $sql) => str_contains(strtolower($sql), 'from `users`'))->count();

        DB::disableQueryLog();

        $this->assertLessThanOrEqual(6, $userSelects);
    }

    /**
     * @return array{0: Incident, 1: StatutoryInvoice}
     */
    private function issuedCase(string $orderId, string $email, string $phone = '9000000099'): array
    {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'C360 Buyer',
            'customer_email' => $email,
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $this->agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Invoice case '.$orderId,
            'description' => 'Invoice case.',
            'status' => IncidentStatus::Open,
            'created_by' => $this->agent->id,
            'updated_by' => $this->agent->id,
            'assigned_to_user_id' => $this->agent->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'support_order_id' => $order->id,
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $orderId,
            'source_order_id' => $orderId,
            'idempotency_key' => 'statutory:rdservice_in:commerce_order:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'payment_method' => 'UPI',
            'currency' => 'INR',
            'customer_name' => 'C360 Buyer',
            'customer_phone' => $phone,
            'customer_email' => $email,
            'billing_state' => 'Maharashtra',
            'billing_address' => '312 dhamankar plaza, Bhiwandi',
            'billing_address_structured' => [
                'line1' => '312 dhamankar plaza',
                'city' => 'Bhiwandi',
                'state' => 'Maharashtra',
                'pincode' => '421302',
            ],
            'branch_code' => 'MUMBAI',
            'place_of_supply_state' => 'Maharashtra',
            'taxable_value' => 422.88,
            'tax_total' => 76.12,
            'order_value' => 499.00,
            'ordered_at' => '2026-09-07 10:00:00',
            'received_at' => now(),
        ]);
        $commerce->items()->create([
            'line_no' => 1,
            'description' => 'Information technology (IT) consulting & support services',
            'hsn_sac' => '998314',
            'qty' => 1,
            'unit_price' => 422.88,
            'gst_percentage' => 18,
            'taxable_value' => 422.88,
            'tax_total' => 76.12,
            'line_total' => 499.00,
        ]);

        $invoice = $this->invoices->issueFromCommerceOrder($commerce->fresh(['items']), $this->agent);

        return [$incident, $invoice];
    }
}
