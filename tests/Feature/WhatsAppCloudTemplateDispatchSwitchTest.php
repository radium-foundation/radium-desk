<?php

namespace Tests\Feature;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\IncidentReferenceService;
use App\Services\Interakt\InteraktOutboundProcessorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppCloudTemplateDispatchSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'interakt.api_key' => 'test-interakt-key',
            'interakt.base_url' => 'https://api.interakt.ai',
            'interakt.templates.request_serial_number.name' => 'support_schedule',
            'interakt.templates.request_serial_number.language_code' => 'en',
            'interakt.templates.request_correct_serial.name' => 'request_correct_serial',
            'interakt.templates.request_correct_serial.language_code' => 'en',
            'interakt.templates.statutory_invoice.name' => 'tax_invoice_pdf',
            'interakt.templates.statutory_invoice.language_code' => 'en',
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
        ]);
    }

    public function test_default_interakt_provider_does_not_call_meta_graph(): void
    {
        config([
            'whatsapp_cloud.outbound_provider' => 'interakt',
            'whatsapp_cloud.enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['id' => 'msg-interakt'], 200),
        ]);

        $dispatch = $this->createDispatch('request_serial_number', 'support_schedule', [
            'body_values' => ['Jane Doe', 'RD-100'],
        ]);

        app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.interakt.ai'));
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('whatsapp_cloud_messages', ['wamid' => 'msg-interakt']);
    }

    public function test_meta_cloud_provider_sends_body_template_and_marks_dispatch_sent(): void
    {
        config([
            'whatsapp_cloud.outbound_provider' => 'meta_cloud',
            'whatsapp_cloud.enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.BODY1']],
            ], 200),
        ]);

        $user = User::factory()->create();
        $dispatch = $this->createDispatch('request_serial_number', 'support_schedule', [
            'body_values' => ['Jane Doe', 'RD-100'],
        ], $user);

        $processed = app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        $this->assertSame(WhatsAppTemplateDispatchStatus::Sent, $processed->status);
        $this->assertSame('wamid.BODY1', $processed->interakt_message_id);

        /** @var WhatsAppCloudMessage $record */
        $record = WhatsAppCloudMessage::query()->where('wamid', 'wamid.BODY1')->first();
        $this->assertNotNull($record);
        $this->assertSame($user->id, $record->sent_by_user_id);
        $this->assertSame('template', $record->message_type);
        $this->assertStringNotContainsString('[Template:', (string) $record->body);
        $this->assertStringContainsString('Jane Doe', (string) $record->body);

        Http::assertSent(function (Request $request): bool {
            $json = $request->data();

            return str_contains($request->url(), 'graph.facebook.com')
                && ($json['type'] ?? null) === 'template'
                && ($json['template']['name'] ?? null) === 'support_schedule'
                && ($json['template']['components'][0]['type'] ?? null) === 'body';
        });
        Http::assertSentCount(1);
    }

    public function test_meta_cloud_sends_statutory_invoice_document_header(): void
    {
        config([
            'whatsapp_cloud.outbound_provider' => 'meta_cloud',
            'whatsapp_cloud.enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.DOC1']],
            ], 200),
        ]);

        $dispatch = $this->createDispatch('statutory_invoice', 'tax_invoice_pdf', [
            'body_values' => ['C360 Buyer', 'INV-26'],
            'document_header' => [
                'url' => 'https://desk.test/provider/statutory-invoice-pdf/9?expires=1&signature=abc',
                'file_name' => 'INV-26.pdf',
            ],
        ]);

        app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        Http::assertSent(function (Request $request): bool {
            $components = $request->data()['template']['components'] ?? [];

            return ($components[0]['type'] ?? null) === 'header'
                && ($components[0]['parameters'][0]['type'] ?? null) === 'document'
                && ($components[0]['parameters'][0]['document']['link'] ?? null) === 'https://desk.test/provider/statutory-invoice-pdf/9?expires=1&signature=abc'
                && ($components[0]['parameters'][0]['document']['filename'] ?? null) === 'INV-26.pdf';
        });
    }

    public function test_meta_cloud_sends_request_correct_serial_url_button(): void
    {
        config([
            'whatsapp_cloud.outbound_provider' => 'meta_cloud',
            'whatsapp_cloud.enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.BTN1']],
            ], 200),
        ]);

        $dispatch = $this->createDispatch('request_correct_serial', 'request_correct_serial', [
            'body_values' => ['Jane Doe', 'RD-200', 'MFS 110'],
            'button_values' => [
                '0' => ['schedule-token-xyz'],
            ],
        ]);

        app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        Http::assertSent(function (Request $request): bool {
            $components = $request->data()['template']['components'] ?? [];
            $button = collect($components)->firstWhere('type', 'button');

            return is_array($button)
                && ($button['sub_type'] ?? null) === 'url'
                && ($button['index'] ?? null) === '0'
                && ($button['parameters'][0]['text'] ?? null) === 'schedule-token-xyz';
        });
    }

    public function test_meta_cloud_graph_error_marks_dispatch_failed(): void
    {
        config([
            'whatsapp_cloud.outbound_provider' => 'meta_cloud',
            'whatsapp_cloud.enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'error' => ['message' => 'Invalid template'],
            ], 400),
        ]);

        $dispatch = $this->createDispatch('request_serial_number', 'support_schedule', [
            'body_values' => ['Jane Doe', 'RD-100'],
        ]);

        $processed = app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        $this->assertSame(WhatsAppTemplateDispatchStatus::Failed, $processed->status);
        $this->assertStringContainsString('HTTP 400', (string) $processed->error_message);
    }

    public function test_meta_cloud_disabled_fails_without_calling_interakt(): void
    {
        config([
            'whatsapp_cloud.outbound_provider' => 'meta_cloud',
            'whatsapp_cloud.enabled' => false,
        ]);

        Http::preventStrayRequests();
        Http::fake();

        $dispatch = $this->createDispatch('request_serial_number', 'support_schedule', [
            'body_values' => ['Jane Doe', 'RD-100'],
        ]);

        $processed = app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        $this->assertSame(WhatsAppTemplateDispatchStatus::Failed, $processed->status);
        $this->assertSame('Meta WhatsApp Cloud API is disabled.', $processed->error_message);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function createDispatch(
        string $templateKey,
        string $templateName,
        array $context,
        ?User $user = null,
    ): WhatsAppTemplateDispatch {
        $user ??= User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-WA4-'.$templateKey,
            'product_name' => 'MFS 110',
            'customer_name' => 'Jane Doe',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'WA-4 switch',
            'description' => 'WA-4 switch.',
            'status' => IncidentStatus::Open,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        return WhatsAppTemplateDispatch::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'triggered_by_user_id' => $user->id,
            'template_key' => $templateKey,
            'template_name' => $templateName,
            'template_display_name' => 'Test',
            'template_purpose' => 'Test',
            'trigger_source' => WhatsAppTemplateTriggerSource::Manual,
            'status' => WhatsAppTemplateDispatchStatus::Pending,
            'customer_phone' => '9876543210',
            'context' => $context,
        ]);
    }
}