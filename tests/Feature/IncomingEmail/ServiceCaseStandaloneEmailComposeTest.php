<?php

namespace Tests\Feature\IncomingEmail;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\TeamAvailabilityStatus;
use App\Enums\TimelineEventType;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use App\Services\Timeline\Sources\OutgoingEmailTimelineEventSource;
use App\Support\Customer360\Customer360ConversationFeedPresenter;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ServiceCaseStandaloneEmailComposeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.reply.enabled' => true,
            'inbound_email.reply.mailboxes' => ['support@radiumbox.com'],
            'inbound_email.gmail.api_base_url' => 'https://gmail.googleapis.com',
            'inbound_email.gmail.http_retry_times' => 1,
            'cashfree.system_user_email' => 'superadmin@radium.local',
            'service_case_assignment.automation_grace_period_enabled' => false,
            'service_case_assignment.round_robin_enabled' => false,
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        User::factory()->create([
            'name' => 'System',
            'email' => 'superadmin@radium.local',
        ])->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_composer_is_available_and_sends_without_an_inbound_email(): void
    {
        [$order, $incident] = $this->createCase('buyer@example.com');
        $admin = $this->createAdmin();

        $thread = $this->actingAs($admin)->getJson(route('dashboard.service-cases.email-thread', $incident));
        $thread->assertOk();
        $thread->assertJsonPath('messages', []);
        $thread->assertJsonPath('can_reply', false);
        $thread->assertJsonPath('reply_to_incoming_email_message_id', null);
        $thread->assertJsonPath('can_compose', true);
        $thread->assertJsonPath('to_email', 'buyer@example.com');
        $this->assertNotEmpty($thread->json('compose_url'));

        $modal = view('customer-360.partials.service-case-email-modal')->render();
        foreach ([
            'Blank / Custom',
            'Order Confirmation / Status Update',
            'Hardware Tracking / Dispatch Update',
            'RD Service Activation / Serial Required',
            'Refund / Wallet Update',
        ] as $label) {
            $this->assertStringContainsString($label, $modal);
        }
        $this->assertSame(5, substr_count($modal, '<option value='));

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response([
                'id' => 'gmail-standalone-1',
                'threadId' => 'thr-standalone-1',
            ], 200),
        ]);

        $response = $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.email-thread.compose', $incident),
            [
                'subject' => 'Update on order RDS8165',
                'body_html' => '<p>Your order is confirmed.</p>',
                'template_key' => 'order_confirmation',
            ],
        );

        $response->assertOk();
        $outgoing = OutgoingEmailMessage::query()->first();
        $this->assertNotNull($outgoing);
        $this->assertSame(OutgoingEmailMessageStatus::Sent, $outgoing->status);
        $this->assertNull($outgoing->in_reply_to_incoming_email_message_id);
        $this->assertSame('order_confirmation', $outgoing->template_key);
        $this->assertSame('buyer@example.com', $outgoing->to_email);
        $this->assertSame($incident->id, $outgoing->incident_id);

        $timeline = app(OutgoingEmailTimelineEventSource::class, ['order' => $order->fresh()])->collect();
        $this->assertTrue($timeline->contains(
            fn ($event): bool => $event->type === TimelineEventType::OutgoingEmail
                && $event->dedupeKey === 'outgoing_email:'.$outgoing->id,
        ));

        $feed = app(Customer360ConversationFeedPresenter::class)->forIncident($incident->fresh(['order']), $admin);
        $this->assertTrue(collect($feed['entries'])->contains(
            fn (array $entry): bool => $entry['channel'] === 'Email'
                && str_contains((string) $entry['preview'], 'Update on order RDS8165'),
        ));
    }

    public function test_agent_without_permission_cannot_compose_or_send(): void
    {
        [, $incident] = $this->createCase('buyer@example.com');
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->assertFalse($agent->can('email.reply'));

        $thread = $this->actingAs($agent)->getJson(route('dashboard.service-cases.email-thread', $incident));
        $thread->assertOk();
        $thread->assertJsonPath('can_compose', false);
        $thread->assertJsonPath('can_reply', false);

        $this->actingAs($agent)->postJson(route('dashboard.service-cases.email-thread.compose', $incident), [
            'subject' => 'Should fail',
            'body_html' => '<p>No.</p>',
            'template_key' => 'blank',
        ])->assertForbidden();

        $this->assertSame(0, OutgoingEmailMessage::query()->count());
    }

    public function test_missing_customer_email_hides_standalone_compose(): void
    {
        [, $incident] = $this->createCase('not-an-email');
        $admin = $this->createAdmin();

        $thread = $this->actingAs($admin)->getJson(route('dashboard.service-cases.email-thread', $incident));
        $thread->assertOk();
        $thread->assertJsonPath('can_compose', false);
        $thread->assertJsonPath('reply_to_incoming_email_message_id', null);
    }

    /**
     * @return array{0: Order, 1: Incident}
     */
    private function createCase(string $email): array
    {
        $creator = User::factory()->create();
        $creator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RDS8165',
            'serial_number' => 'SN-STANDALONE',
            'product_name' => 'FM220',
            'device_model' => 'FM220',
            'customer_name' => 'Standalone Customer',
            'customer_phone' => '9876508888',
            'customer_email' => $email,
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Standalone email case',
            'description' => 'No inbound email yet.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        return [$order, $incident];
    }

    private function createAdmin(): User
    {
        $admin = User::factory()->create([
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
            'availability_updated_at' => now(),
        ]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $admin;
    }
}
