<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\ZeptomailOutboundEmail;
use App\Services\IncidentReferenceService;
use App\Services\IncomingEmail\IncomingEmailConversationService;
use App\Support\Customer360\Customer360ConversationFeedPresenter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360ZeptomailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_email_workspace_lists_zeptomail_with_bounce_badge(): void
    {
        [$agent, , $incident] = $this->createCase();

        ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-c360',
            'incident_id' => $incident->id,
            'order_id' => $incident->order_id,
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'customer@example.com',
            'subject' => 'Invoice attached',
            'event_status' => ZeptomailOutboundEmail::STATUS_HARD_BOUNCE,
            'sent_at' => '2026-12-11 10:00:00',
            'bounced_at' => '2026-12-11 10:05:00',
            'bounce_reason' => 'invalid-mailbox',
        ]);

        $thread = app(IncomingEmailConversationService::class)->threadForIncident($incident, $agent);
        $zeptomail = collect($thread['messages'] ?? [])
            ->first(fn (array $message): bool => ($message['direction'] ?? '') === 'zeptomail');

        $this->assertNotNull($zeptomail);
        $this->assertSame('ZeptoMail', $zeptomail['source_label']);
        $this->assertSame('Bounced', $zeptomail['status_label']);
        $this->assertTrue($zeptomail['email_bounced']);

        $feed = app(Customer360ConversationFeedPresenter::class)->forIncident($incident, $agent);
        $emailRows = collect($feed['entries'])->where('channel', 'Email')->values();
        $this->assertCount(1, $emailRows);
        $this->assertSame('Invoice attached', $emailRows[0]['preview']);
        $this->assertSame('bounced', $emailRows[0]['status']);
        $this->assertTrue($emailRows[0]['email_bounced']);
        $this->assertStringNotContainsString('ZeptoMail', (string) $emailRows[0]['preview']);
    }

    /**
     * @return array{0: User, 1: Order, 2: Incident}
     */
    private function createCase(): array
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $creator = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-ZM-001',
            'serial_number' => 'SN-ZM-001',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Customer',
            'customer_email' => 'customer@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'ZeptoMail case',
            'description' => 'ZeptoMail case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        return [$agent, $order, $incident];
    }
}
