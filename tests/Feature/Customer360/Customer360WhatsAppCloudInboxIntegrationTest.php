<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Services\Timeline\Sources\WhatsAppTimelineEventSource;
use App\Support\Customer360\Customer360CommunicationSectionPresenter;
use App\Support\Customer360\Customer360ConversationFeedPresenter;
use App\Support\Customer360\Customer360OverflowMenuPresenter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class Customer360WhatsAppCloudInboxIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['whatsapp_cloud.enabled' => true]);
    }

    public function test_communication_section_uses_cloud_last_inbound_and_whatsapp_inbox_url(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Kolkata'));
        [$agent, $order, $incident] = $this->createCase();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P33IN',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need help from cloud',
            'media_status' => 'none',
            'sent_at' => Carbon::parse('2026-12-10 11:30:00', 'Asia/Kolkata'),
        ]);

        $whatsapp = collect(
            app(Customer360CommunicationSectionPresenter::class)->forIncident($incident, $agent)['channels'],
        )->firstWhere('key', 'whatsapp');

        $this->assertNotNull($whatsapp['last_inbound_at']);
        $this->assertNull($whatsapp['interakt_url']);
        $this->assertSame(
            route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]),
            $whatsapp['whatsapp_inbox_url'],
        );
        $this->assertStringNotContainsString('—', (string) $whatsapp['last_inbound_label']);
    }

    public function test_conversation_feed_prefers_cloud_messages_over_interakt(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Kolkata'));
        [$agent, $order, $incident] = $this->createCase();

        \App\Models\InteraktMessage::query()->create([
            'message_id' => 'legacy-msg',
            'customer_phone' => '9876543210',
            'direction' => \App\Enums\InteraktMessageDirection::Incoming,
            'message_type' => 'text',
            'text' => 'Old interakt only',
            'sent_at' => Carbon::parse('2026-01-01 10:00:00', 'Asia/Kolkata'),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P33FEED',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Fresh cloud ping',
            'media_status' => 'none',
            'sent_at' => Carbon::parse('2026-12-10 11:45:00', 'Asia/Kolkata'),
        ]);

        $feed = app(Customer360ConversationFeedPresenter::class)->forIncident($incident, $agent);
        $whatsappEntries = collect($feed['entries'])->where('channel', 'WhatsApp')->values();

        $this->assertTrue($whatsappEntries->isNotEmpty());
        $this->assertSame('Fresh cloud ping', $whatsappEntries->first()['preview']);
    }

    public function test_timeline_whatsapp_card_points_to_whatsapp_inbox_when_cloud_enabled(): void
    {
        [$agent, $order, $incident] = $this->createCase();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P33TL',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Timeline cloud',
            'media_status' => 'none',
            'sent_at' => now()->subMinutes(10),
        ]);

        $events = app()->makeWith(WhatsAppTimelineEventSource::class, ['order' => $order])->collect();

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('Open in WhatsApp Inbox', $event->actionLabel);
        $this->assertSame(
            route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]),
            $event->actionUrl,
        );
    }

    public function test_drawer_and_overflow_menu_surface_whatsapp_inbox_deep_link(): void
    {
        [$agent, $order, $incident] = $this->createCase();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P33UI',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Drawer cloud',
            'media_status' => 'none',
            'sent_at' => now()->subMinute(),
        ]);

        $inboxUrl = route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="'.$inboxUrl.'"', $html);
        $this->assertStringContainsString('aria-label="WhatsApp"', $html);
        $this->assertMatchesRegularExpression(
            '/c360-stitch-actions[\\s\\S]*href="'.preg_quote($inboxUrl, '/').'"/',
            $html,
        );
        $this->assertStringNotContainsString('WhatsApp / Interakt', $html);

        $menu = app(Customer360OverflowMenuPresenter::class)->build($incident, $agent, $order);
        $whatsappItem = collect($menu['groups'])
            ->flatMap(fn (array $group): array => $group['items'])
            ->firstWhere('id', 'contact-whatsapp');

        $this->assertSame($inboxUrl, $whatsappItem['href'] ?? null);
    }

    /**
     * @return array{0: User, 1: Order, 2: Incident}
     */
    private function createCase(): array
    {
        $agent = User::factory()->create(['name' => 'Cloud Agent', 'first_name' => 'Cloud']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-P33-WA',
            'serial_number' => 'SN-P33',
            'product_name' => 'FM220',
            'device_model' => 'FM220',
            'customer_name' => 'Cloud Customer',
            'customer_phone' => '9876543210',
            'customer_email' => 'cloud@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Cloud WhatsApp case',
            'description' => 'Cloud WhatsApp case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        return [$agent, $order, $incident];
    }
}