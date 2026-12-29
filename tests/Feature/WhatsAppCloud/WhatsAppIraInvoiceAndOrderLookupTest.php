<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceDocument;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsAppIraInvoiceAndOrderLookupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.offline_auto_reply_enabled' => false,
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_phase' => 'phase_2',
            'whatsapp_cloud.qa_auto_reply_max_per_thread_24h' => 5,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.com',
        ]);

        Cache::flush();
        Storage::fake('local');
    }

    public function test_invoice_request_offers_storefront_url_and_yes_sends_verified_pdfs(): void
    {
        Order::factory()->create([
            'order_id' => 'RDS10001',
            'customer_phone' => '9876543210',
        ]);

        $first = $this->issuedInvoice('INV-10001', 'RDS10001', '9876543210');
        $second = $this->issuedInvoice('INV-10002', 'RDS10002', '9876543210');
        $third = $this->issuedInvoice('INV-10003', 'RDS10003', '9876543210');

        $offer = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'i need invoice',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('reply', $offer['action']);
        $this->assertStringContainsString('https://radiumbox.com/login', (string) $offer['reply']);
        $this->assertStringContainsString('You have 3 recent GST invoices', (string) $offer['reply']);
        $this->assertStringContainsString('Reply **YES**', (string) $offer['reply']);
        $this->assertTrue(Cache::has('wa:ira:invoice_offer:919876543210'));

        Http::fake([
            'graph.facebook.com/*/media' => Http::response(['id' => 'media-upload-ira'], 200),
            'graph.facebook.com/*/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.IRA1']]], 200)
                ->push(['messages' => [['id' => 'wamid.IRA2']]], 200)
                ->push(['messages' => [['id' => 'wamid.IRA3']]], 200)
                ->push(['messages' => [['id' => 'wamid.IRA4']]], 200)
                ->push(['messages' => [['id' => 'wamid.IRA5']]], 200),
        ]);

        $inboundYes = $this->inboundMessage('YES', 'wamid.YES');
        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inboundYes));
        $this->assertFalse(Cache::has('wa:ira:invoice_offer:919876543210'));
        $this->assertSame(3, WhatsAppCloudMessage::query()
            ->where('direction', 'outbound')
            ->where('message_type', 'document')
            ->where('is_auto_reply', true)
            ->count());

        unset($first, $second, $third);
    }

    public function test_order_id_lookup_returns_db_status_for_owner_and_hands_off_otherwise(): void
    {
        Order::factory()->create([
            'order_id' => 'RDS22198',
            'customer_phone' => '8886340672',
            'customer_name' => 'R THIPPESWAMY',
            'transaction_id' => 'REF998877',
            'serial_number' => '10500999',
        ]);

        WhatsAppCloudContact::query()->create([
            'wa_id' => '919951513531',
            'customer_phone' => '9951513531',
            'linked_order_id' => 'RDS22198',
            'linked_customer_phone' => '8886340672',
            'linked_at' => now(),
        ]);

        $owned = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'Hi, I need help with order RDS22198',
            'text',
            'existing_customer',
            true,
            '919951513531',
        );

        $this->assertSame('reply', $owned['action']);
        $this->assertStringContainsString('RDS22198', (string) $owned['reply']);
        $this->assertStringContainsString('REF998877', (string) $owned['reply']);
        $this->assertStringContainsString('10500999', (string) $owned['reply']);

        $unverified = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'Hi, I need help with order RDS22198',
            'text',
            'non_customer',
            true,
            '919000000000',
        );
        $this->assertSame('handoff', $unverified['action']);

        $refund = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'refund RDS22198',
            'text',
            'existing_customer',
            true,
            '918886340672',
        );
        $this->assertSame('handoff', $refund['action']);
    }

    private function issuedInvoice(string $number, string $orderId, string $phone): StatutoryInvoice
    {
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => $number,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder,
            'source_id' => $orderId,
            'source_order_id' => $orderId,
            'idempotency_key' => 'ira:invoice:'.$number,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'buyer_name' => 'Test Buyer',
            'buyer_phone' => $phone,
            'billing_address' => 'Delhi',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => '100.00',
            'discount' => '0.00',
            'tax_total' => '18.00',
            'cgst' => '9.00',
            'sgst' => '9.00',
            'igst' => '0.00',
            'rounding' => '0.00',
            'invoice_value' => '118.00',
            'issued_at' => now(),
        ]);

        $path = 'statutory-invoices/'.$invoice->id.'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 '.$number);

        StatutoryInvoiceDocument::query()->create([
            'invoice_id' => $invoice->id,
            'status' => StatutoryInvoiceDocumentStatus::Generated,
            'disk' => 'local',
            'path' => $path,
            'content_type' => 'application/pdf',
            'checksum' => hash('sha256', '%PDF-1.4 '.$number),
            'generated_at' => now(),
        ]);

        return $invoice;
    }

    private function inboundMessage(string $body, string $wamid): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100200300',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
        ]);
    }
}
