<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Mail\HardwareTrackingUpdateMail;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShortLink;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Customer360\HardwareTrackingShareAuditTrail;
use App\Services\IncidentReferenceService;
use App\Services\SystemSettingsService;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360HardwareTrackingShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RolePermissionSeeder::class);
        config(['mail.enabled' => true, 'ira.business_timeline.enabled' => true]);
    }

    public function test_tracking_email_shortens_courier_url_when_short_links_enabled(): void
    {
        config(['short_links.enabled' => true]);
        [$operator, $incident] = $this->fixture(customerEmail: 'shortlink@example.com');

        $this->actingAs($operator)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.email', $incident))
            ->assertOk();

        Mail::assertSent(HardwareTrackingUpdateMail::class, function (HardwareTrackingUpdateMail $mail): bool {
            $text = $mail->render();

            return str_contains($text, 'https://ra8.in/')
                && ! str_contains($text, 'shiprocket.co/tracking');
        });

        $this->assertSame(1, ShortLink::query()->where('source', 'tracking')->count());
    }

    public function test_tracking_email_keeps_long_url_when_short_links_disabled(): void
    {
        config(['short_links.enabled' => false]);
        [$operator, $incident] = $this->fixture(customerEmail: 'longurl@example.com');

        $this->actingAs($operator)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.email', $incident))
            ->assertOk();

        Mail::assertSent(HardwareTrackingUpdateMail::class, function (HardwareTrackingUpdateMail $mail): bool {
            return str_contains($mail->render(), 'shiprocket.co/tracking');
        });

        $this->assertSame(0, ShortLink::query()->count());
    }

    public function test_authorized_operator_emails_tracking_update_with_audit_and_timeline(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'buyer@example.com');

        $this->actingAs($operator)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.email', $incident))
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(HardwareTrackingUpdateMail::class, function (HardwareTrackingUpdateMail $mail): bool {
            return $mail->hasTo('buyer@example.com');
        });

        $audit = AuditLog::query()
            ->where('event', HardwareTrackingShareAuditTrail::EVENT_EMAIL_SENT)
            ->where('auditable_id', $incident->id)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('***@example.com', $audit->new_values['recipient'] ?? null);

        $timeline = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());
        $hasOutgoing = $timeline->items()->contains(
            fn ($item) => str_contains(strtolower($item->title), 'tracking')
                || $item->matchesFilter('messages_calls'),
        );
        $this->assertTrue($hasOutgoing);
    }

    public function test_cancelled_email_flow_does_not_send(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'buyer@example.com');

        $this->actingAs($operator)
            ->from(route('dashboard.service-cases.customer-360', $incident))
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk();

        Mail::assertNothingSent();
    }

    public function test_support_agent_can_email_tracking_update(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        [$_, $incident] = $this->fixture(customerEmail: 'agent-share@example.com', actor: $agent);

        $this->actingAs($agent)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.email', $incident))
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(HardwareTrackingUpdateMail::class, 1);
    }

    public function test_failed_email_when_delivery_disabled_writes_no_audit(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'fail@example.com');
        config(['mail.enabled' => false]);

        $this->actingAs($operator)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.email', $incident))
            ->assertStatus(422);

        Mail::assertNothingSent();
        $this->assertSame(0, AuditLog::query()->where('event', HardwareTrackingShareAuditTrail::EVENT_EMAIL_SENT)->count());
    }

    public function test_unconfigured_template_keeps_the_wa_me_fallback(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'fallback@example.com');

        $this->actingAs($operator)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-c360-hardware-tracking-whatsapp="https://wa.me/', false)
            ->assertDontSee('data-c360-hardware-tracking-channel="whatsapp"', false);
    }

    public function test_configured_template_sends_six_body_values_without_fabricating_scans(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'track-wa@example.com');
        $this->enableTrackingTemplate();

        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['id' => 'msg-track-1'], 200),
        ]);

        $this->actingAs($operator)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.whatsapp', $incident))
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(function (Request $request): bool {
            $template = $request->data()['template'] ?? [];

            return ($template['name'] ?? null) === 'order_tracking_update'
                && ($template['bodyValues'] ?? null) === [
                    'Hardware Buyer',
                    'RBP-P30-76-EMAIL',
                    'In Transit',
                    'Courier not available',
                    '77190077601',
                    'No courier scan yet',
                ]
                && ! array_key_exists('headerValues', $template)
                && ! array_key_exists('fileName', $template);
        });

        $audit = AuditLog::query()
            ->where('event', HardwareTrackingShareAuditTrail::EVENT_WHATSAPP_SENT)
            ->where('auditable_id', $incident->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('**********00', $audit->new_values['recipient'] ?? null);
        $this->assertSame($operator->id, $audit->user_id);

        $timeline = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());
        $this->assertTrue($timeline->items()->contains(
            fn ($item) => str_contains($item->title, 'Hardware tracking update sent on WhatsApp'),
        ));

        $this->actingAs($operator)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-c360-hardware-tracking-channel="whatsapp"', false)
            ->assertDontSee('data-c360-hardware-tracking-whatsapp=', false);
    }

    public function test_tracking_whatsapp_failure_does_not_record_success_audit(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'track-fail@example.com');
        $this->enableTrackingTemplate();

        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['message' => 'rejected'], 422),
        ]);

        $this->actingAs($operator)
            ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.whatsapp', $incident))
            ->assertStatus(422);

        $this->assertSame(0, AuditLog::query()->where('event', HardwareTrackingShareAuditTrail::EVENT_WHATSAPP_SENT)->count());
        Mail::assertNothingSent();
    }

    public function test_tracking_whatsapp_lock_rejects_a_second_submission(): void
    {
        [$operator, $incident] = $this->fixture(customerEmail: 'track-lock@example.com');
        $this->enableTrackingTemplate();
        Http::fake();

        $lock = Cache::lock('hardware-tracking.whatsapp.'.$incident->id, 30);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($operator)
                ->postJson(route('dashboard.service-cases.customer-360.hardware-tracking.whatsapp', $incident))
                ->assertStatus(422)
                ->assertJsonPath('message', 'A WhatsApp tracking update is already in progress.');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
        $this->assertSame(0, AuditLog::query()->where('event', HardwareTrackingShareAuditTrail::EVENT_WHATSAPP_SENT)->count());
    }

    private function enableTrackingTemplate(): void
    {
        config([
            'interakt.api_key' => 'test-interakt-key',
            'interakt.base_url' => 'https://api.interakt.ai',
            'interakt.templates.order_tracking_update.name' => 'order_tracking_update',
            'interakt.templates.order_tracking_update.language_code' => 'en',
        ]);

        foreach ([
            'notifications.whatsapp.enabled' => true,
            'whatsapp.api_enabled' => true,
        ] as $key => $value) {
            SystemSetting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => $value ? '1' : '0'],
            );
            app(SystemSettingsService::class)->forget($key);
        }
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function fixture(?string $customerEmail = null, ?User $actor = null): array
    {
        $operator = $actor ?? User::factory()->create(['is_active' => true, 'name' => 'Hardware Ops']);
        if (! $actor instanceof User) {
            $operator->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        }

        $order = Order::query()->create([
            'order_id' => 'RBP-P30-76-EMAIL',
            'product_name' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456700',
            'customer_email' => $customerEmail,
            'status' => 'active',
            'created_by' => $operator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware tracking share',
            'description' => 'Hardware tracking share.',
            'status' => IncidentStatus::Open,
            'created_by' => $operator->id,
            'updated_by' => $operator->id,
            'assigned_to_user_id' => $operator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-RBP-P30-76',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $order->order_id,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:RBP-P30-76',
            'payload_hash' => hash('sha256', 'RBP-P30-76'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $order->order_id,
            'commerce_order_id' => $commerce->id,
            'support_order_id' => $order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'ingested_at' => now(),
        ]);

        Shipment::query()->create([
            'shipment_no' => 'HW-RBP-P30-76',
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'ext-order-p30-76',
            'external_shipment_id' => 'ext-ship-p30-76',
            'awb' => '77190077601',
            'provider_track_normalized' => 'in_transit',
            'provider_tracked_at' => now(),
            'idempotency_key' => 'hw:track:'.Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
        ]);

        return [$operator, $incident];
    }
}
