<?php

namespace Tests\Feature\StatutoryInvoice;

use App\Enums\CommerceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Jobs\AutoEmailIssuedCommerceStatutoryInvoiceJob;
use App\Mail\StatutoryInvoiceMail;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\User;
use App\Services\StatutoryInvoice\StatutoryInvoiceService;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CommerceStatutoryInvoiceAutoEmailTest extends TestCase
{
    use RefreshDatabase;

    private StatutoryInvoiceService $invoices;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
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
        $this->actor = User::factory()->create(['is_active' => true]);
        $this->actor->assignRole(RolePermissionSeeder::ROLE_ADMIN);
    }

    public function test_commerce_invoice_issuance_does_not_auto_dispatch_email_by_default(): void
    {
        Queue::fake();
        Mail::fake();

        $order = $this->commerceOrder('RDS-AUTO-EMAIL-1', 'auto-invoice@example.com');
        $this->invoices->issueFromCommerceOrder($order->fresh(['items']), $this->actor);

        Queue::assertNotPushed(AutoEmailIssuedCommerceStatutoryInvoiceJob::class);
        Mail::assertNothingSent();
    }

    public function test_auto_email_job_is_idempotent_when_run_manually(): void
    {
        Mail::fake();

        $order = $this->commerceOrder('RDS-AUTO-EMAIL-1B', 'auto-invoice@example.com');
        $invoice = $this->invoices->issueFromCommerceOrder($order->fresh(['items']), $this->actor);

        (new AutoEmailIssuedCommerceStatutoryInvoiceJob((int) $invoice->id))
            ->handle(app(StatutoryInvoiceShareService::class));

        Mail::assertSent(StatutoryInvoiceMail::class, 1);
        $this->assertTrue(
            AuditLog::query()
                ->where('event', StatutoryInvoiceShareAuditTrail::EVENT_EMAIL_SENT)
                ->where('new_values->invoice_id', $invoice->id)
                ->exists()
        );

        (new AutoEmailIssuedCommerceStatutoryInvoiceJob((int) $invoice->id))
            ->handle(app(StatutoryInvoiceShareService::class));

        Mail::assertSent(StatutoryInvoiceMail::class, 1);
    }

    public function test_commerce_invoice_issuance_dispatches_auto_email_when_config_enabled(): void
    {
        Queue::fake();
        config(['statutory_invoices.commerce_auto_email_on_issuance' => true]);

        $order = $this->commerceOrder('RDS-AUTO-EMAIL-1C', 'auto-invoice@example.com');
        $invoice = $this->invoices->issueFromCommerceOrder($order->fresh(['items']), $this->actor);

        Queue::assertPushed(AutoEmailIssuedCommerceStatutoryInvoiceJob::class, function (AutoEmailIssuedCommerceStatutoryInvoiceJob $job) use ($invoice): bool {
            return $job->statutoryInvoiceId === (int) $invoice->id;
        });
    }

    public function test_auto_email_skips_when_customer_email_is_missing(): void
    {
        Queue::fake();
        Mail::fake();

        $order = $this->commerceOrder('RDS-AUTO-EMAIL-2', null);
        $invoice = $this->invoices->issueFromCommerceOrder($order->fresh(['items']), $this->actor);

        (new AutoEmailIssuedCommerceStatutoryInvoiceJob((int) $invoice->id))
            ->handle(app(StatutoryInvoiceShareService::class));

        Mail::assertNothingSent();
        $this->assertFalse(
            AuditLog::query()
                ->where('event', StatutoryInvoiceShareAuditTrail::EVENT_EMAIL_SENT)
                ->where('new_values->invoice_id', $invoice->id)
                ->exists()
        );
    }

    private function commerceOrder(string $sourceId, ?string $email): CommerceOrder
    {
        $order = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $sourceId,
            'source_order_id' => $sourceId,
            'idempotency_key' => 'statutory:rdservice_in:commerce_order:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => 'Auto Email Customer',
            'customer_phone' => '9876501234',
            'customer_email' => $email,
            'billing_state' => 'Delhi',
            'billing_address' => 'Nehru Place, New Delhi',
            'branch_code' => 'DELHI-RETAIL',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => 422.88,
            'tax_total' => 76.12,
            'order_value' => 499,
            'ordered_at' => now(),
            'received_at' => now(),
        ]);
        $order->items()->create([
            'line_no' => 1,
            'description' => 'Information technology (IT) consulting & support services',
            'hsn_sac' => '998314',
            'qty' => 1,
            'unit_price' => 422.88,
            'gst_percentage' => 18,
            'taxable_value' => 422.88,
            'tax_total' => 76.12,
            'line_total' => 499,
        ]);

        return $order->fresh(['items']);
    }
}
