<?php

namespace Tests\Feature\Interakt;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\IncidentReferenceService;
use App\Services\Interakt\InteraktOutboundProcessorService;
use App\Services\Interakt\InteraktService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InteraktDocumentHeaderPayloadTest extends TestCase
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
        ]);
    }

    public function test_body_only_template_payload_omits_document_header_fields(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['id' => 'msg-body-only'], 200),
        ]);

        $dispatch = $this->dispatchWithContext([
            'body_values' => ['Jane Doe', 'RD3437991'],
        ]);

        app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        Http::assertSent(function (Request $request): bool {
            $template = $request->data()['template'] ?? [];

            return ($template['name'] ?? null) === 'support_schedule'
                && ($template['languageCode'] ?? null) === 'en'
                && ($template['bodyValues'] ?? null) === ['Jane Doe', 'RD3437991']
                && ! array_key_exists('headerValues', $template)
                && ! array_key_exists('fileName', $template);
        });
    }

    public function test_document_header_uses_one_https_url_and_filename(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['id' => 'msg-doc'], 200),
        ]);

        $dispatch = $this->dispatchWithContext([
            'body_values' => ['C360 Buyer', 'INV-26'],
            'document_header' => [
                'url' => 'https://desk.test/provider/statutory-invoice-pdf/9?expires=1&signature=abc',
                'file_name' => 'INV-26.pdf',
            ],
        ]);

        app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        Http::assertSent(function (Request $request): bool {
            $template = $request->data()['template'] ?? [];

            return ($template['headerValues'] ?? null) === [
                'https://desk.test/provider/statutory-invoice-pdf/9?expires=1&signature=abc',
            ]
                && ($template['fileName'] ?? null) === 'INV-26.pdf'
                && ($template['bodyValues'] ?? null) === ['C360 Buyer', 'INV-26'];
        });
    }

    public function test_invalid_document_header_does_not_call_interakt(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $dispatch = $this->dispatchWithContext([
            'body_values' => ['C360 Buyer', 'INV-26'],
            'document_header' => [
                'url' => 'http://desk.test/invoice.pdf',
                'file_name' => 'INV-26.pdf',
            ],
        ]);

        $failed = app(InteraktOutboundProcessorService::class)->processDispatch($dispatch->id);

        $this->assertSame(WhatsAppTemplateDispatchStatus::Failed, $failed->status);
        Http::assertNothingSent();
    }

    public function test_service_rejects_a_document_header_without_making_an_http_call(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $result = app(InteraktService::class)->sendTemplateMessage('+91', '9876543210', [
            'name' => 'tax_invoice_pdf',
            'languageCode' => 'en',
            'headerValues' => ['http://desk.test/invoice.pdf'],
            'fileName' => 'INV-26.pdf',
            'bodyValues' => ['C360 Buyer', 'INV-26'],
        ]);

        $this->assertFalse($result->success);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function dispatchWithContext(array $context): WhatsAppTemplateDispatch
    {
        $user = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-DOC-HEADER',
            'product_name' => 'MFS 110',
            'customer_name' => 'C360 Buyer',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Document header',
            'description' => 'Document header.',
            'status' => IncidentStatus::Open,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        return WhatsAppTemplateDispatch::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'triggered_by_user_id' => $user->id,
            'template_key' => 'request_serial_number',
            'template_name' => 'support_schedule',
            'template_display_name' => 'Support',
            'template_purpose' => 'Request Serial Number',
            'trigger_source' => WhatsAppTemplateTriggerSource::Manual,
            'status' => WhatsAppTemplateDispatchStatus::Pending,
            'customer_phone' => '9876543210',
            'context' => $context,
        ]);
    }
}
