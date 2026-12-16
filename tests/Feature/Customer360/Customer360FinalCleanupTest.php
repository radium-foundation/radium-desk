<?php

namespace Tests\Feature\Customer360;

use App\Data\Timeline\BusinessTimelineItem;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\BusinessMilestoneType;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\TimelineEventType;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\Timeline\Customer360TimelineSourceRegistry;
use App\Services\Timeline\Sources\RadiumBoxSyncTimelineEventSource;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class Customer360FinalCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_owner_and_product_card_are_compact_and_flat(): void
    {
        $agent = User::factory()->create([
            'first_name' => 'Shipra',
            'last_name' => 'Nair',
            'name' => 'Shipra Nair',
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $order = Order::query()->create([
            'order_id' => 'RDS3770',
            'serial_number' => 'SN-RDS3770',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Cleanup Customer',
            'customer_phone' => '9000000377',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Cleanup case',
            'description' => 'Cleanup case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $owner = strpos($html, 'c360-stitch-owner');
        $icon = strpos($html, 'bi-person');
        $name = strpos($html, '>Shipra<');
        $this->assertNotFalse($owner);
        $this->assertNotFalse($icon);
        $this->assertNotFalse($name);
        $this->assertLessThan($name, $icon);
        $this->assertStringNotContainsString('c360-ops-header-meta-label">Owner', $html);
        $this->assertStringNotContainsString('c360-agent-initials', $html);
        $this->assertStringNotContainsString('c360-device-card-rows', $html);
        $this->assertStringContainsString('c360-product-heading', $html);
        $this->assertStringContainsString('c360-product-facts', $html);
        $this->assertStringContainsString('Order:', $html);
        $this->assertStringContainsString('RDS3770', $html);
        $this->assertStringContainsString('>Serial<', $html);
        $this->assertStringContainsString('data-copy-value="SN-RDS3770"', $html);
        $this->assertStringContainsString('>RD Service<', $html);
        $this->assertStringContainsString('>Service Plan<', $html);
        $this->assertStringContainsString('>Warranty<', $html);
        $this->assertStringContainsString('>AMC<', $html);
        $this->assertStringContainsString('data-c360-stitch-card="activity"', $html);
        $this->assertMatchesRegularExpression('/>\s*Timeline\s*</', $html);
        $this->assertStringNotContainsString('Case activity', $html);
        $this->assertLessThan(
            strpos($html, 'data-c360-stitch-card="activity"'),
            strpos($html, 'data-c360-stitch-card="conversations"'),
        );
        $this->assertStringNotContainsString('Synchronization history', $html);
        $this->assertStringNotContainsString('customer-360-sync-history', $html);
        $this->assertStringContainsString('>Synced<', $html);
        $this->assertStringContainsString('title="WhatsApp / Interakt"', $html);
        $this->assertStringContainsString('title="Email thread &amp; compose"', $html);
        $this->assertStringContainsString('data-c360-email-thread-url="'.route('dashboard.service-cases.email-thread', $incident).'"', $html);
        $this->assertStringContainsString('data-c360-whatsapp-interakt-url="https://app.interakt.ai"', $html);
        $this->assertStringContainsString('Open in Interakt', $html);
        $this->assertStringContainsString('Continue in WhatsApp', $html);
        $this->assertTrue(collect(app(Customer360TimelineSourceRegistry::class)->sourcesForOrder($order))
            ->contains(fn ($source): bool => $source instanceof RadiumBoxSyncTimelineEventSource));

        $history = view('customer-360.partials.sync-history', [
            'sync_history' => [[
                'title' => 'Serial synchronized',
                'date' => '03 Dec',
                'time' => '10:00',
                'icon' => 'success',
            ]],
        ])->render();
        $this->assertStringContainsString('Synchronization history', $history);
        $this->assertStringContainsString('Serial synchronized', $history);
    }

    public function test_conversation_previews_follow_existing_direction(): void
    {
        $longCustomer = str_repeat('Customer wrote this inbound sentence. ', 8);
        $html = view('customer-360.partials.conversation-feed', [
            'conversationFeed' => [
                'preview_limit' => 4,
                'entries' => [
                    [
                        'channel' => 'WhatsApp',
                        'occurred_at' => '2026-12-03T10:00:00+05:30',
                        'timestamp_label' => '03 Dec, 10:00 AM',
                        'preview' => 'Outbound WhatsApp template that should stay on one line',
                        'attribution' => null,
                    ],
                    [
                        'channel' => 'Email',
                        'occurred_at' => '2026-12-03T09:00:00+05:30',
                        'timestamp_label' => '03 Dec, 09:00 AM',
                        'preview' => 'Outbound email subject that should stay on one line',
                        'attribution' => null,
                    ],
                    [
                        'channel' => 'Note',
                        'occurred_at' => '2026-12-03T08:00:00+05:30',
                        'timestamp_label' => '03 Dec, 08:00 AM',
                        'preview' => 'Team note that should stay on one line',
                        'attribution' => 'Shipra',
                    ],
                    [
                        'channel' => 'WhatsApp',
                        'occurred_at' => '2026-12-03T07:00:00+05:30',
                        'timestamp_label' => '03 Dec, 07:00 AM',
                        'preview' => $longCustomer,
                        'attribution' => 'Customer',
                    ],
                    [
                        'channel' => 'Note',
                        'occurred_at' => '2026-12-02T07:00:00+05:30',
                        'timestamp_label' => '02 Dec, 07:00 AM',
                        'preview' => 'Older hidden note',
                        'attribution' => 'System',
                    ],
                ],
            ],
            'healthCard' => [],
            'timelineTabUrl' => '/timeline',
        ])->render();

        $this->assertStringNotContainsString('Recent communication', $html);
        $this->assertSame(4, substr_count($html, 'c360-feed-preview--compact'));
        $this->assertStringContainsString('c360-feed-preview--inbound', $html);
        $this->assertStringContainsString($longCustomer, $html);
        $this->assertStringContainsString('data-c360-feed-more', $html);
        $this->assertStringContainsString('>less<', $html);
        $this->assertStringNotContainsString('is-clamped', $html);
        $this->assertStringContainsString('by Shipra', $html);
        $this->assertMatchesRegularExpression('/data-c360-v2-feed-attribution>\s*Customer\s*</', $html);
        $this->assertLessThan(
            strpos($html, 'Outbound email subject'),
            strpos($html, 'Outbound WhatsApp template'),
        );
        $this->assertStringContainsString('data-c360-v2-feed-extra', $html);
        $this->assertStringContainsString('View all →', $html);
    }

    public function test_raw_control_is_compact_and_only_present_when_events_exist(): void
    {
        $empty = view('components.c360.business-timeline-item', [
            'item' => $this->timelineItem('No raw', []),
        ])->render();
        $this->assertStringNotContainsString('c360-raw-control', $empty);
        $this->assertStringNotContainsString('Show Raw Events', $empty);

        $single = view('components.c360.business-timeline-item', [
            'item' => $this->timelineItem('One raw', [$this->timelineEvent('audit:1', 'First raw event')]),
        ])->render();
        $this->assertStringContainsString('>Details<', $single);
        $this->assertStringNotContainsString('Details (', $single);
        $this->assertStringNotContainsString('>Raw<', $single);
        $this->assertStringContainsString('First raw event', $single);
        $this->assertStringContainsString('data-timeline-raw-details', $single);

        $multiple = view('components.c360.business-timeline-item', [
            'item' => $this->timelineItem('Two raw', [
                $this->timelineEvent('audit:1', 'First raw event'),
                $this->timelineEvent('audit:2', 'Second raw event'),
            ], 2),
        ])->render();
        $this->assertStringContainsString('Details (2)', $multiple);
        $this->assertStringNotContainsString('Raw (2)', $multiple);
        $this->assertStringContainsString('Second raw event', $multiple);
        $this->assertStringNotContainsString('Show Raw Events', $multiple);
    }

    /**
     * @param  list<TimelineEvent>  $events
     */
    private function timelineItem(string $title, array $events, int $rawCount = 1): BusinessTimelineItem
    {
        return new BusinessTimelineItem(
            id: 'milestone-'.$title,
            type: BusinessMilestoneType::SystemUpdate,
            occurredAt: Carbon::parse('2026-12-03 10:00:00'),
            title: $title,
            summary: '',
            rawCount: $events === [] ? 0 : $rawCount,
            rawEvents: $events,
            searchText: [$title],
            filterTags: ['system'],
        );
    }

    private function timelineEvent(string $key, string $title): TimelineEvent
    {
        return new TimelineEvent(
            type: TimelineEventType::AuditEvent,
            occurredAt: Carbon::parse('2026-12-03 10:00:00'),
            title: $title,
            actor: new TimelineActor('System'),
            dedupeKey: $key,
        );
    }
}
