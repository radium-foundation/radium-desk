<?php

namespace Tests\Unit\Operations;

use App\Enums\IncidentSource;
use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\TeamAvailabilityStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Services\Operations\SupportActivityMetricsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SupportActivityMetricsServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-07-06 14:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_customer_touches_include_manual_whatsapp_inbox_replies_without_template_double_count(): void
    {
        $agent = $this->createAgent();

        AuditLog::query()->create([
            'user_id' => $agent->id,
            'event' => 'whatsapp.template_sent',
            'auditable_type' => User::class,
            'auditable_id' => 1,
            'new_values' => ['trigger_source' => WhatsAppTemplateTriggerSource::Manual->value],
            'created_at' => now(),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.MANUAL-TEXT-1',
            'phone_number_id' => '555',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Thanks for your patience.',
            'media_status' => 'none',
            'sent_by_user_id' => $agent->id,
            'is_auto_reply' => false,
            'created_at' => now(),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.TEMPLATE-SKIP',
            'phone_number_id' => '555',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'driver_installation_guide',
            'media_status' => 'none',
            'sent_by_user_id' => $agent->id,
            'is_auto_reply' => false,
            'created_at' => now(),
        ]);

        $metrics = app(SupportActivityMetricsService::class)->metricsFor($agent);

        $this->assertSame(2, $metrics->effort);
        $this->assertSame(2, $metrics->breakdown['whatsapp']);
    }

    public function test_customer_touches_include_manual_email_inbox_replies(): void
    {
        $agent = $this->createAgent();
        [$incident, $incoming] = $this->createIncomingThread($agent);

        OutgoingEmailMessage::query()->create([
            'in_reply_to_incoming_email_message_id' => $incoming->id,
            'incident_id' => $incident->id,
            'order_id' => $incident->order_id,
            'mailbox' => 'support@example.com',
            'to_email' => 'customer@example.com',
            'subject' => 'Re: Help',
            'body_html' => '<p>Reply</p>',
            'preview' => 'Reply',
            'sent_by_user_id' => $agent->id,
            'status' => OutgoingEmailMessageStatus::Sent,
            'provider' => 'gmail',
            'sent_at' => now(),
        ]);

        AuditLog::query()->create([
            'user_id' => $agent->id,
            'event' => 'notification.dispatched',
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'created_at' => now(),
        ]);

        $metrics = app(SupportActivityMetricsService::class)->metricsFor($agent);

        $this->assertSame(2, $metrics->effort);
        $this->assertSame(2, $metrics->breakdown['emails']);
    }

    public function test_customer_touches_count_inbox_email_when_no_notification_audit_exists(): void
    {
        $agent = $this->createAgent();
        [, $incoming] = $this->createIncomingThread($agent);

        OutgoingEmailMessage::query()->create([
            'in_reply_to_incoming_email_message_id' => $incoming->id,
            'incident_id' => $incoming->incident_id,
            'mailbox' => 'support@example.com',
            'to_email' => 'customer@example.com',
            'subject' => 'Re: Help',
            'body_html' => '<p>Only inbox</p>',
            'preview' => 'Only inbox',
            'sent_by_user_id' => $agent->id,
            'status' => OutgoingEmailMessageStatus::Sent,
            'provider' => 'gmail',
            'sent_at' => now(),
        ]);

        $metrics = app(SupportActivityMetricsService::class)->metricsFor($agent);

        $this->assertSame(1, $metrics->effort);
        $this->assertSame(1, $metrics->breakdown['emails']);
    }

    private function createAgent(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    /**
     * @return array{0: Incident, 1: IncomingEmailMessage}
     */
    private function createIncomingThread(User $agent): array
    {
        $order = Order::query()->create([
            'order_id' => 'RD9001001',
            'serial_number' => 'SN-METRICS',
            'customer_name' => 'Metrics Customer',
            'product_name' => 'RBX',
            'device_model' => 'RBX',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'Email case',
            'description' => 'Email case.',
            'status' => 'open',
            'created_by' => $agent->id,
        ]);

        $incoming = IncomingEmailMessage::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'mailbox' => 'support@example.com',
            'from_email' => 'customer@example.com',
            'subject' => 'Need help',
            'body_text' => 'Please help',
            'received_at' => now()->subHour(),
            'thread_id' => 'thread-metrics-1',
            'rfc_message_id' => '<metrics-in-1@example.com>',
        ]);

        return [$incident, $incoming];
    }
}
