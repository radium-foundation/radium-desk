<?php

namespace Tests\Feature;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ServiceOrderPaymentStatus;
use App\Enums\ServiceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\Order;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GlobalSearchStatutoryInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->finance = User::factory()->create();
        $this->finance->assignRole(RolePermissionSeeder::ROLE_ADMIN);
    }

    public function test_finance_user_finds_standalone_desk_service_and_desk_pos_invoices_without_fallbacks(): void
    {
        $serviceInvoice = $this->createInvoice([
            'invoice_number' => 'INV-0767652',
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::ServiceOrder,
            'source_id' => 'SVC-680',
            'source_order_id' => 'SVC-680',
            'buyer_name' => 'Radium Service Buyer',
            'buyer_gstin' => '07AABCU9603R1ZM',
            'invoice_value' => '112100.00',
            'issued_at' => '2026-10-28 09:15:00',
        ]);

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => '  inv-0767652  ']))
            ->assertOk()
            ->assertJsonPath('match_count', 1)
            ->assertJsonPath('incident_ids', [])
            ->assertJsonPath('results.0.type', 'statutory_invoice')
            ->assertJsonPath('results.0.entity_id', $serviceInvoice->id)
            ->assertJsonPath('results.0.invoice_number', 'INV-0767652')
            ->assertJsonPath('results.0.document_type', 'tax_invoice')
            ->assertJsonPath('results.0.document_type_label', 'Tax Invoice')
            ->assertJsonPath('results.0.status', 'issued')
            ->assertJsonPath('results.0.status_label', 'Issued')
            ->assertJsonPath('results.0.channel', 'desk_service')
            ->assertJsonPath('results.0.channel_label', 'Desk service POS')
            ->assertJsonPath('results.0.source_reference', 'SVC-680')
            ->assertJsonPath('results.0.customer_name', 'Radium Service Buyer')
            ->assertJsonPath('results.0.buyer_gstin', '07AABCU9603R1ZM')
            ->assertJsonPath('results.0.issued_at_display', '28 Oct 2026')
            ->assertJsonPath('results.0.total_formatted', '₹1,12,100.00')
            ->assertJsonPath('results.0.url', route('finance.invoices.show', $serviceInvoice))
            ->assertJsonMissingPath('intake')
            ->assertJsonMissingPath('historical');

        $posInvoice = $this->createInvoice([
            'invoice_number' => 'INV-0767700',
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::InventorySale,
            'source_id' => '8801',
            'source_order_id' => 'POS-6746',
            'buyer_name' => 'Walk-in Buyer',
            'invoice_value' => '1180.00',
            'issued_at' => '2026-11-02 11:00:00',
        ]);

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => 'INV-0767700']))
            ->assertOk()
            ->assertJsonPath('match_count', 1)
            ->assertJsonPath('results.0.type', 'statutory_invoice')
            ->assertJsonPath('results.0.entity_id', $posInvoice->id)
            ->assertJsonPath('results.0.channel', 'desk_pos')
            ->assertJsonPath('results.0.channel_label', 'Desk POS')
            ->assertJsonPath('results.0.source_reference', 'POS-6746')
            ->assertJsonPath('results.0.document_type_label', 'Tax Invoice')
            ->assertJsonPath('results.0.url', route('finance.invoices.show', $posInvoice))
            ->assertJsonMissingPath('intake')
            ->assertJsonMissingPath('historical');
    }

    public function test_finance_user_finds_statutory_invoice_from_service_order_reference(): void
    {
        $invoice = $this->createInvoice([
            'invoice_number' => 'INV-0767652',
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::ServiceOrder,
            'source_id' => 'SVC-680',
            'source_order_id' => 'SVC-680',
            'buyer_name' => 'Service Order Buyer',
            'invoice_value' => '112100.00',
            'issued_at' => '2026-10-28 09:15:00',
        ]);

        $customer = InventoryCustomer::query()->create([
            'name' => 'Service Order Buyer',
            'phone' => '9999900680',
        ]);
        $branch = InventoryBranch::query()->create([
            'code' => 'DELHI',
            'name' => 'Delhi',
            'is_active' => true,
        ]);
        ServiceOrder::query()->create([
            'order_number' => 'SVC-680',
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'buyer_name' => $customer->name,
            'buyer_phone' => $customer->phone,
            'status' => ServiceOrderStatus::Invoiced,
            'payment_status' => ServiceOrderPaymentStatus::Paid,
            'subtotal' => 95000,
            'tax_total' => 17100,
            'discount' => 0,
            'total' => 112100,
            'statutory_invoice_id' => $invoice->id,
            'created_by' => $this->finance->id,
        ]);

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => 'svc-680']))
            ->assertOk()
            ->assertJsonPath('match_count', 1)
            ->assertJsonPath('incident_ids', [])
            ->assertJsonPath('results.0.type', 'statutory_invoice')
            ->assertJsonPath('results.0.entity_id', $invoice->id)
            ->assertJsonPath('results.0.invoice_number', 'INV-0767652')
            ->assertJsonPath('results.0.source_reference', 'SVC-680')
            ->assertJsonPath('results.0.url', route('finance.invoices.show', $invoice))
            ->assertJsonMissingPath('intake')
            ->assertJsonMissingPath('historical');
    }

    public function test_finance_user_finds_gst_credit_note_by_cn_number(): void
    {
        $creditNote = $this->createInvoice([
            'invoice_number' => 'CN-2026-0001',
            'document_type' => StatutoryInvoiceDocumentType::CreditNote,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::CancellationAdjustment,
            'source_id' => 'credit-note-source-1',
            'buyer_name' => 'Credit Note Buyer',
            'buyer_gstin' => '27AAAAA0000A1Z5',
            'invoice_value' => '1180.00',
            'issued_at' => '2026-10-12 10:00:00',
        ]);

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => 'cn-2026-0001']))
            ->assertOk()
            ->assertJsonPath('match_count', 1)
            ->assertJsonPath('incident_ids', [])
            ->assertJsonPath('results.0.type', 'statutory_invoice')
            ->assertJsonPath('results.0.entity_id', $creditNote->id)
            ->assertJsonPath('results.0.invoice_number', 'CN-2026-0001')
            ->assertJsonPath('results.0.document_type', 'credit_note')
            ->assertJsonPath('results.0.document_type_label', 'Credit Note')
            ->assertJsonPath('results.0.status_label', 'Issued')
            ->assertJsonPath('results.0.customer_name', 'Credit Note Buyer')
            ->assertJsonPath('results.0.issued_at_display', '12 Oct 2026')
            ->assertJsonPath('results.0.total_formatted', '₹1,180.00')
            ->assertJsonPath('results.0.url', route('finance.invoices.show', $creditNote))
            ->assertJsonMissingPath('intake')
            ->assertJsonMissingPath('historical');
    }

    public function test_user_without_finance_view_does_not_receive_statutory_invoice_results(): void
    {
        $invoice = $this->createInvoice([
            'invoice_number' => 'INV-0767652',
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::ServiceOrder,
            'source_id' => 'SVC-680',
            'source_order_id' => 'SVC-680',
            'buyer_name' => 'Hidden Invoice Buyer',
            'invoice_value' => '112100.00',
        ]);

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $response = $this->actingAs($agent)
            ->getJson(route('search.index', ['q' => 'INV-0767652']))
            ->assertOk()
            ->assertJsonPath('match_count', 0)
            ->assertJsonPath('results', [])
            ->assertJsonPath('incident_ids', []);

        $response->assertDontSee(route('finance.invoices.show', $invoice), false);
        $response->assertDontSee('Hidden Invoice Buyer', false);
        $response->assertDontSee('"statutory_invoice"', false);

        $this->actingAs($agent)
            ->get(route('search.index', ['q' => 'INV-0767652']))
            ->assertRedirect(route('dashboard', ['q' => 'INV-0767652']));
    }

    public function test_invoice_linked_to_a_viewable_incident_still_resolves_to_the_service_case(): void
    {
        $order = Order::query()->create([
            'order_id' => 'RD-LINKED-INV-001',
            'serial_number' => 'SN-LINKED-INV',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Linked Case Customer',
            'status' => 'active',
            'created_by' => $this->finance->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Linked statutory invoice case',
            'description' => 'Linked statutory invoice case.',
            'status' => IncidentStatus::Open,
            'created_by' => $this->finance->id,
            'updated_by' => $this->finance->id,
            'assigned_to_user_id' => $this->finance->id,
        ]);

        $this->createInvoice([
            'invoice_number' => 'INV-0767111',
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::SupportOrder,
            'source_id' => 'support-'.$order->id,
            'support_order_id' => $order->id,
            'buyer_name' => 'Linked Case Customer',
            'invoice_value' => '2500.00',
        ]);

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => 'INV-0767111']))
            ->assertOk()
            ->assertJsonPath('match_count', 1)
            ->assertJsonPath('incident_ids.0', $incident->id)
            ->assertJsonPath('results.0.type', 'service_case')
            ->assertJsonPath('results.0.incident_id', $incident->id)
            ->assertJsonMissingPath('intake')
            ->assertJsonMissingPath('historical');
    }

    public function test_nonexistent_invoice_number_keeps_historical_reprint_for_finance_users(): void
    {
        Http::fake();

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => 'INV-9990001']))
            ->assertOk()
            ->assertJsonPath('match_count', 0)
            ->assertJsonPath('results', [])
            ->assertJsonMissingPath('historical');

        $this->actingAs($this->finance)
            ->getJson(route('search.index', ['q' => 'INV9990001']))
            ->assertOk()
            ->assertJsonPath('match_count', 0)
            ->assertJsonPath('results', [])
            ->assertJsonPath('historical.query', 'INV9990001')
            ->assertJsonPath('historical.kind', 'invoice')
            ->assertJsonPath('historical.url', route('finance.invoices.historical', ['q' => 'INV9990001']))
            ->assertJsonMissingPath('intake');
    }

    public function test_non_ajax_search_redirects_standalone_invoice_to_finance_detail(): void
    {
        $invoice = $this->createInvoice([
            'invoice_number' => 'INV-0767652',
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::ServiceOrder,
            'source_id' => 'SVC-680',
            'source_order_id' => 'SVC-680',
            'buyer_name' => 'Redirect Buyer',
            'invoice_value' => '112100.00',
        ]);

        $this->actingAs($this->finance)
            ->get(route('search.index', ['q' => 'INV-0767652']))
            ->assertRedirect(route('finance.invoices.show', $invoice));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createInvoice(array $attributes): StatutoryInvoice
    {
        return StatutoryInvoice::query()->create([
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'idempotency_key' => 'search:'.uniqid('', true),
            'buyer_name' => 'Buyer',
            'invoice_value' => '0.00',
            'taxable_value' => '0.00',
            'tax_total' => '0.00',
            'issued_at' => '2026-10-28 09:15:00',
            ...$attributes,
        ]);
    }
}
