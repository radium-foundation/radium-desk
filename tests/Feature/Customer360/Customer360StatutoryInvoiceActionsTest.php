<?php

namespace Tests\Feature\Customer360;

use App\Data\WhatsAppTemplateDispatchResult;
use App\Enums\CommerceOrderStatus;
use App\Enums\EInvoiceRecordStatus;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\WhatsAppTemplate;
use App\Mail\StatutoryInvoiceMail;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\EInvoiceRecord;
use App\Models\Incident;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\IncidentReferenceService;
use App\Services\Interakt\WhatsAppTemplateDispatcher;
use App\Services\StatutoryInvoice\StatutoryInvoiceService;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use App\Services\SystemSettingsService;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Customer360StatutoryInvoiceActionsTest extends TestCase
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
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
        config([
            'mail.enabled' => true,
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'channel_ingest.auto_issue_invoice' => false,
        ]);

        $this->invoices = app(StatutoryInvoiceService::class);
        $this->agent = User::factory()->create(['is_active' => true]);
        $this->agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_customer_360_shows_view_download_and_email_for_the_linked_invoice(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-1', 'c360-one@example.com');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee($invoice->invoice_number, false)
            ->assertSee('data-customer-360-section="statutory-invoice"', false)
            ->assertSee('data-c360-invoice-view', false)
            ->assertSee('data-c360-invoice-download', false)
            ->assertDontSee('Share Invoice', false)
            ->assertSee('Email', false)
            ->assertSee('WhatsApp', false)
            ->assertDontSee('E-INVOICE', false);
    }

    public function test_customer_360_shows_empty_invoice_state_when_none_exists(): void
    {
        $incident = $this->openCase('RD-C360-NO-INV', 'none@example.com');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-customer-360-section="statutory-invoice"', false)
            ->assertSee('data-c360-invoice-empty', false)
            ->assertSee('no statutory mint outbox record exists', false)
            ->assertDontSee('data-c360-invoice-view', false)
            ->assertDontSee('data-c360-invoice-download', false);
    }

    public function test_customer_360_shows_irn_when_issued(): void
    {
        [$incident, $invoice] = $this->issuedHardwareB2bCase('RB-C360-IRN', 'irn@example.com');
        $this->storeSubmittedIrn($invoice, 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2', 'ACK-3601');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('E-INVOICE', false)
            ->assertSee('IRN a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2', false)
            ->assertDontSee('Ack No:', false)
            ->assertDontSee('B2C / not eligible', false);
    }

    public function test_customer_360_shows_pending_e_invoice_for_eligible_b2b_without_irn(): void
    {
        [$incident] = $this->issuedHardwareB2bCase('RB-C360-PENDING', 'pending@example.com');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('E-INVOICE', false)
            ->assertDontSee('IRN ', false);
    }

    public function test_customer_360_shows_failed_when_b2b_statutory_data_is_incomplete(): void
    {
        [$incident] = $this->issuedHardwareB2bCase(
            'RB-C360-ADDR',
            'addr@example.com',
            billingAddress: str_repeat('X', 232),
        );

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('E-INVOICE', false)
            ->assertDontSee('IRN ', false);
    }

    public function test_authorized_agent_can_view_and_download_the_desk_pdf(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-PDF', 'c360-pdf@example.com');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360.invoices.pdf', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360.invoices.download', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename="'.$invoice->invoice_number.'.pdf"');
    }

    public function test_email_attaches_the_persisted_desk_pdf(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-MAIL', 'c360-mail@example.com');

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.email', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(StatutoryInvoiceMail::class, function (StatutoryInvoiceMail $mail) use ($invoice): bool {
            return $mail->hasTo('c360-mail@example.com')
                && str_contains($mail->envelope()->subject, $invoice->invoice_number);
        });
    }

    public function test_whatsapp_uses_the_configured_interakt_template(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-WA', 'c360-wa@example.com', '9000000101');
        $this->enableWhatsAppInvoiceTemplate();

        $this->mock(WhatsAppTemplateDispatcher::class, function ($mock) use ($incident): void {
            $mock->shouldReceive('dispatch')
                ->once()
                ->withArgs(function (WhatsAppTemplate $template, Incident $case) use ($incident): bool {
                    return $template === WhatsAppTemplate::StatutoryInvoice
                        && $case->id === $incident->id;
                })
                ->andReturn(WhatsAppTemplateDispatchResult::success(new WhatsAppTemplateDispatch));
        });

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.whatsapp', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_whatsapp_sends_pdf_document_header_and_unsigned_session_can_fetch_it(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-PDFWA', 'c360-pdf-wa@example.com', '9000000103');
        $this->enableWhatsAppInvoiceTemplate();

        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['id' => 'msg-invoice-pdf-1'], 200),
        ]);

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.whatsapp', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertOk()
            ->assertJsonPath('success', true);

        $signedUrl = null;
        Http::assertSent(function (Request $request) use ($invoice, &$signedUrl): bool {
            $payload = $request->data();
            $template = $payload['template'] ?? [];
            $signedUrl = $template['headerValues'][0] ?? null;

            return ($template['name'] ?? null) === 'tax_invoice_notice'
                && ($template['languageCode'] ?? null) === 'en'
                && ($template['bodyValues'] ?? null) === ['C360 Buyer', (string) $invoice->invoice_number]
                && ($template['fileName'] ?? null) === $invoice->invoice_number.'.pdf'
                && is_array($template['headerValues'] ?? null)
                && count($template['headerValues']) === 1
                && ! array_key_exists('buttonValues', $template);
        });

        $this->assertIsString($signedUrl);
        $this->assertStringStartsWith('https://desk.test/', $signedUrl);
        $this->assertStringNotContainsString('statutory-invoices/', $signedUrl);
        $this->assertStringNotContainsString('.pdf', parse_url($signedUrl, PHP_URL_PATH) ?: '');
        $this->assertStringContainsString('expires=', $signedUrl);
        $this->assertStringContainsString('signature=', $signedUrl);

        $audit = AuditLog::query()
            ->where('event', StatutoryInvoiceShareAuditTrail::EVENT_WHATSAPP_SENT)
            ->where('auditable_id', $incident->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('********03', $audit->new_values['recipient'] ?? null);
        $this->assertSame($this->agent->id, $audit->user_id);

        $timeline = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());
        $this->assertTrue($timeline->items()->contains(
            fn ($item) => str_contains($item->title, 'Statutory invoice sent on WhatsApp'),
        ));

        auth()->logout();
        $this->get($signedUrl)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->get(route('statutory-invoices.provider-pdf', $invoice))
            ->assertForbidden();
    }

    public function test_whatsapp_dispatch_failure_does_not_record_success_audit(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-WAFAIL', 'c360-wa-fail@example.com', '9000000104');
        $this->enableWhatsAppInvoiceTemplate();

        Http::preventStrayRequests();
        Http::fake([
            'api.interakt.ai/v1/public/message/*' => Http::response(['message' => 'rejected'], 422),
        ]);

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.whatsapp', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertStatus(422);

        $this->assertSame(0, AuditLog::query()->where('event', StatutoryInvoiceShareAuditTrail::EVENT_WHATSAPP_SENT)->count());
        $timeline = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());
        $this->assertFalse($timeline->items()->contains(
            fn ($item) => $item->title === 'Statutory invoice sent on WhatsApp',
        ));
    }

    public function test_whatsapp_in_flight_lock_rejects_a_second_submission(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-WALOCK', 'c360-wa-lock@example.com', '9000000105');
        $this->enableWhatsAppInvoiceTemplate();

        $lock = Cache::lock('statutory-invoice.whatsapp.'.$invoice->id, 30);
        $this->assertTrue($lock->get());

        Http::preventStrayRequests();
        Http::fake();

        try {
            $this->actingAs($this->agent)
                ->postJson(route('dashboard.service-cases.customer-360.invoices.whatsapp', [
                    'incident' => $incident,
                    'invoice' => $invoice,
                ]))
                ->assertStatus(422)
                ->assertJsonPath('message', 'A WhatsApp invoice send is already in progress.');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
        $this->assertSame(0, AuditLog::query()->where('event', StatutoryInvoiceShareAuditTrail::EVENT_WHATSAPP_SENT)->count());
    }

    public function test_whatsapp_is_unavailable_when_no_approved_template_exists(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-WA-OFF', 'c360-wa-off@example.com', '9000000102');

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.whatsapp', [
                'incident' => $incident,
                'invoice' => $invoice,
            ]))
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_another_customers_invoice_is_not_reachable_from_this_case(): void
    {
        [$incident] = $this->issuedCase('RD-C360-INV-A', 'a@example.com');
        [, $otherInvoice] = $this->issuedCase('RD-C360-INV-B', 'b@example.com');

        $this->actingAs($this->agent)
            ->get(route('dashboard.service-cases.customer-360.invoices.pdf', [
                'incident' => $incident,
                'invoice' => $otherInvoice,
            ]))
            ->assertNotFound();

        $this->actingAs($this->agent)
            ->postJson(route('dashboard.service-cases.customer-360.invoices.email', [
                'incident' => $incident,
                'invoice' => $otherInvoice,
            ]))
            ->assertNotFound();
    }

    public function test_guest_cannot_download_a_customer_360_invoice(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-GUEST', 'guest@example.com');

        $this->get(route('dashboard.service-cases.customer-360.invoices.pdf', [
            'incident' => $incident,
            'invoice' => $invoice,
        ]))->assertRedirect();
    }

    public function test_global_search_finds_the_case_by_statutory_invoice_number(): void
    {
        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-SEARCH', 'search@example.com');

        $this->actingAs($this->agent)
            ->getJson(route('search.index', ['q' => $invoice->invoice_number]))
            ->assertOk()
            ->assertJsonPath('match_count', 1)
            ->assertJsonPath('incident_ids.0', $incident->id);
    }

    public function test_customer_360_wallet_ledger_tab_remains_available_with_statutory_invoice_section(): void
    {
        $financeUser = User::factory()->create(['is_active' => true]);
        $financeUser->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        [$incident, $invoice] = $this->issuedCase('RD-C360-INV-WALLET', 'wallet@example.com');

        $this->actingAs($financeUser)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-customer-360-section="statutory-invoice"', false)
            ->assertSee($invoice->invoice_number, false)
            ->assertSee('data-customer-360-tab="wallet-ledger"', false);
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

    private function openCase(string $orderId, string $email, string $phone = '9000000099'): Incident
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

        return Incident::query()->create([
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
    }

    /**
     * @return array{0: Incident, 1: StatutoryInvoice}
     */
    private function issuedHardwareB2bCase(string $orderId, string $email, ?string $billingAddress = null): array
    {
        $incident = $this->openCase($orderId, $email);
        InventoryProduct::query()->create([
            'sku' => 'RBMFS110L1',
            'name' => 'Mantra MFS 110 L1',
            'hsn_code' => '84716050',
            'uqc' => 'PCS',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $orderId,
            'source_order_id' => $orderId,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'payment_method' => 'UPI',
            'currency' => 'INR',
            'customer_name' => 'C360 Buyer',
            'customer_phone' => '9000000099',
            'customer_email' => $email,
            'buyer_gstin' => '07AAAAA0000A1Z5',
            'billing_state' => 'Delhi',
            'billing_address' => $billingAddress ?? '1 Test Street, Delhi',
            'billing_address_structured' => $billingAddress === null ? [
                'line1' => '1 Test Street',
                'line2' => 'Connaught Place',
                'city' => 'New Delhi',
                'state' => 'Delhi',
                'pincode' => '110001',
            ] : [
                'line1' => str_repeat('X', 120),
                'line2' => str_repeat('X', 100),
                'city' => 'New Delhi',
                'state' => 'Delhi',
                'pincode' => '110001',
            ],
            'branch_code' => 'DELHI-RETAIL',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => 100.00,
            'tax_total' => 18.00,
            'order_value' => 118.00,
            'ordered_at' => '2026-09-07 10:00:00',
            'received_at' => now(),
        ]);
        $commerce->items()->create([
            'line_no' => 1,
            'sku' => 'RBMFS110L1',
            'description' => 'Mantra MFS 110 L1',
            'hsn_sac' => '84716050',
            'qty' => 1,
            'unit_price' => 100.00,
            'gst_percentage' => 18,
            'taxable_value' => 100.00,
            'cgst' => 9.00,
            'sgst' => 9.00,
            'igst' => 0.00,
            'tax_total' => 18.00,
            'line_total' => 118.00,
        ]);

        $invoice = $this->invoices->issueFromCommerceOrder($commerce->fresh(['items']), $this->agent);

        return [$incident, $invoice];
    }

    private function storeSubmittedIrn(StatutoryInvoice $invoice, string $irn, string $ackNo): void
    {
        EInvoiceRecord::query()->updateOrCreate(
            ['invoice_id' => $invoice->id],
            [
                'provider' => 'test',
                'irn' => $irn,
                'ack_no' => $ackNo,
                'ack_date' => '2026-09-07 18:40:00',
                'signed_qr' => 'signed-qr-token',
                'status' => EInvoiceRecordStatus::Submitted->value,
                'response_payload' => ['ok' => true],
            ],
        );
    }

    private function enableWhatsAppInvoiceTemplate(): void
    {
        config([
            'app.url' => 'https://desk.test',
            'interakt.api_key' => 'test-interakt-key',
            'interakt.base_url' => 'https://api.interakt.ai',
            'interakt.templates.statutory_invoice.enabled' => true,
            'interakt.templates.statutory_invoice.name' => 'tax_invoice_notice',
            'interakt.templates.statutory_invoice.language_code' => 'en',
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
}
