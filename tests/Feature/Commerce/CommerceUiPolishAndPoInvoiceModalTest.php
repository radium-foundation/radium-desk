<?php

namespace Tests\Feature\Commerce;

use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchasePaymentStatus;
use App\Models\GoodsReceipt;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasingDocument;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CommerceUiPolishAndPoInvoiceModalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->ensurePurchasingTables();
    }

    public function test_commerce_list_pages_render_ok_with_compact_chrome(): void
    {
        Order::factory()->create([
            'created_by' => $this->admin->id,
            'order_id' => 'RD-P1-ORDER',
            'customer_name' => 'P1 Customer',
        ]);

        $this->actingAs($this->admin)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Orders')
            ->assertSee('name="order_id"', false)
            ->assertSee('name="serial_number"', false)
            ->assertSee('name="customer_name"', false)
            ->assertSee('name="transaction_id"', false)
            ->assertSee('RD-P1-ORDER');

        $this->actingAs($this->admin)
            ->get(route('inventory.hardware-fulfilments.index'))
            ->assertOk()
            ->assertSee('Hardware Operations')
            ->assertSee('Work Queue');

        $this->actingAs($this->admin)
            ->get(route('inventory.hardware-fulfilments.index', ['queue' => 'open']))
            ->assertOk()
            ->assertSee('This list shows only Hardware Fulfilment records');

        $this->actingAs($this->admin)
            ->get(route('inventory.hardware-fulfilments.index', ['queue' => 'awaiting']))
            ->assertOk()
            ->assertSee('Do not create fulfilments from this page.');

        $this->actingAs($this->admin)
            ->get(route('purchasing.purchase-orders.index'))
            ->assertOk()
            ->assertSee('Purchase Orders');

        $this->actingAs($this->admin)
            ->get(route('pos.upi.intents.index'))
            ->assertOk()
            ->assertSee('UPI pending payments');

        $this->actingAs($this->admin)
            ->get(route('pos.upi.payments.index'))
            ->assertOk()
            ->assertSee('Verify UPI payments');

        $this->actingAs($this->admin)
            ->get(route('pos.upi.customer-requests.index'))
            ->assertOk()
            ->assertSee('Customer / WhatsApp UPI requests');
    }

    public function test_purchase_order_index_exposes_inline_upload_modal_for_pending_invoice(): void
    {
        $po = $this->createPurchaseOrder(PurchaseOrderStatus::Received, 'PO-P1-MODAL', 100, 18, 118);
        GoodsReceipt::query()->create([
            'receipt_number' => 'GR-P1-1',
            'purchase_order_id' => $po->id,
            'vendor_id' => $po->vendor_id,
            'branch_id' => $po->branch_id,
            'status' => 'completed',
        ]);

        $html = (string) $this->actingAs($this->admin)
            ->get(route('purchasing.purchase-orders.index'))
            ->assertOk()
            ->assertSee('Upload supplier invoice for PO-P1-MODAL', false)
            ->assertSee('id="poInvoiceUploadModal"', false)
            ->assertSee('name="redirect_to"', false)
            ->assertSee('purchase_orders_index', false)
            ->getContent();

        $this->assertStringContainsString(route('purchasing.supplier-invoices.store', $po), $html);
        $this->assertStringContainsString('GR-P1-1', $html);
        $this->assertStringNotContainsString('btn-outline-warning', $html);
    }

    public function test_inline_po_invoice_upload_records_invoice_and_returns_to_index(): void
    {
        Storage::fake('local');
        config(['r2.endpoint' => '']);

        $po = $this->createPurchaseOrder(PurchaseOrderStatus::Sent, 'PO-P1-UPLOAD', 200, 36, 236);

        $this->actingAs($this->admin)
            ->from(route('purchasing.purchase-orders.index'))
            ->post(route('purchasing.supplier-invoices.store', $po), [
                'redirect_to' => 'purchase_orders_index',
                'upload_purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'INV-P1-001',
                'invoice_date' => now()->toDateString(),
                'invoice_amount' => '236.00',
                'taxable_amount' => '200.00',
                'document' => UploadedFile::fake()->create('invoice.pdf', 32, 'application/pdf'),
            ])
            ->assertRedirect(route('purchasing.purchase-orders.index'))
            ->assertSessionHas('status', 'Supplier invoice recorded for PO-P1-UPLOAD.');

        $invoice = SupplierInvoice::query()->where('supplier_invoice_number', 'INV-P1-001')->firstOrFail();
        $this->assertSame($po->id, $invoice->purchase_order_id);
        $this->assertSame(PurchasePaymentStatus::Unpaid, $invoice->payment_status);

        $document = PurchasingDocument::query()
            ->where('related_type', SupplierInvoice::class)
            ->where('related_id', $invoice->id)
            ->firstOrFail();
        $this->assertSame('local', $document->disk);
        Storage::disk('local')->assertExists($document->path);

        $this->actingAs($this->admin)
            ->get(route('purchasing.purchase-orders.index'))
            ->assertOk()
            ->assertSee('Recorded');
    }

    public function test_direct_supplier_invoice_store_without_redirect_to_still_opens_invoice_show(): void
    {
        $po = $this->createPurchaseOrder(PurchaseOrderStatus::Sent, 'PO-P1-DIRECT', 50, 9, 59);

        $response = $this->actingAs($this->admin)
            ->post(route('purchasing.supplier-invoices.store', $po), [
                'supplier_invoice_number' => 'INV-P1-DIRECT',
                'invoice_date' => now()->toDateString(),
                'invoice_amount' => '59.00',
            ]);

        $invoice = SupplierInvoice::query()->where('supplier_invoice_number', 'INV-P1-DIRECT')->firstOrFail();

        $response->assertRedirect(route('purchasing.supplier-invoices.show', $invoice));

        $this->actingAs($this->admin)
            ->get(route('purchasing.supplier-invoices.create', $po))
            ->assertOk()
            ->assertSee('Supplier invoice for PO-P1-DIRECT');
    }

    public function test_inline_po_invoice_upload_validation_failure_returns_to_index(): void
    {
        $po = $this->createPurchaseOrder(PurchaseOrderStatus::Received, 'PO-P1-INVALID', 10, 1.8, 11.8);

        $this->actingAs($this->admin)
            ->from(route('purchasing.purchase-orders.index'))
            ->post(route('purchasing.supplier-invoices.store', $po), [
                'redirect_to' => 'purchase_orders_index',
                'upload_purchase_order_id' => $po->id,
                'invoice_date' => now()->toDateString(),
                'invoice_amount' => '11.80',
            ])
            ->assertRedirect(route('purchasing.purchase-orders.index'))
            ->assertSessionHasErrors('supplier_invoice_number');

        $this->assertSame(0, SupplierInvoice::query()->count());
    }

    private function createPurchaseOrder(
        PurchaseOrderStatus $status,
        string $poNumber,
        float $subtotal,
        float $tax,
        float $grandTotal,
    ): PurchaseOrder {
        $this->ensurePurchasingTables();

        $vendor = Vendor::query()->create([
            'vendor_code' => 'V-'.substr($poNumber, -4),
            'business_name' => 'Vendor '.$poNumber,
            'is_active' => true,
        ]);
        $branch = InventoryBranch::query()->create([
            'code' => 'BR-'.$poNumber,
            'name' => 'Branch '.$poNumber,
            'is_active' => true,
        ]);
        $product = InventoryProduct::query()->create([
            'sku' => 'SKU-'.$poNumber,
            'name' => 'Product '.$poNumber,
            'gst_percentage' => 18,
            'is_active' => true,
        ]);
        $po = PurchaseOrder::query()->create([
            'po_number' => $poNumber,
            'vendor_id' => $vendor->id,
            'branch_id' => $branch->id,
            'po_date' => now()->toDateString(),
            'status' => $status,
            'subtotal' => $subtotal,
            'tax_total' => $tax,
            'grand_total' => $grandTotal,
            'sent_at' => $status === PurchaseOrderStatus::Draft ? null : now(),
        ]);
        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'sku' => $product->sku,
            'quantity_ordered' => 1,
            'quantity_received' => $status === PurchaseOrderStatus::Received ? 1 : 0,
            'unit_cost' => $subtotal,
            'tax_rate' => 18,
            'discount_amount' => 0,
            'line_total' => $grandTotal,
        ]);

        return $po;
    }

    private function ensurePurchasingTables(): void
    {
        if (! Schema::hasTable('vendors')) {
            Schema::create('vendors', function (Blueprint $table): void {
                $table->id();
                $table->string('vendor_code')->nullable();
                $table->string('business_name');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table): void {
                $table->id();
                $table->string('po_number')->unique();
                $table->foreignId('vendor_id');
                $table->foreignId('branch_id');
                $table->date('po_date');
                $table->string('status');
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->decimal('tax_total', 12, 2)->default(0);
                $table->decimal('grand_total', 12, 2)->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchase_order_items')) {
            Schema::create('purchase_order_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('purchase_order_id');
                $table->foreignId('product_id');
                $table->string('sku');
                $table->unsignedInteger('quantity_ordered');
                $table->unsignedInteger('quantity_received')->default(0);
                $table->decimal('unit_cost', 12, 2);
                $table->decimal('tax_rate', 8, 2)->default(0);
                $table->decimal('discount_amount', 12, 2)->default(0);
                $table->decimal('line_total', 12, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('goods_receipts')) {
            Schema::create('goods_receipts', function (Blueprint $table): void {
                $table->id();
                $table->string('receipt_number')->unique();
                $table->foreignId('purchase_order_id');
                $table->foreignId('vendor_id')->nullable();
                $table->foreignId('branch_id')->nullable();
                $table->string('status')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('supplier_invoices')) {
            Schema::create('supplier_invoices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('vendor_id');
                $table->foreignId('purchase_order_id');
                $table->foreignId('goods_receipt_id')->nullable();
                $table->string('supplier_invoice_number')->nullable();
                $table->date('invoice_date')->nullable();
                $table->decimal('invoice_amount', 12, 2)->default(0);
                $table->decimal('taxable_amount', 12, 2)->nullable();
                $table->decimal('cgst_amount', 12, 2)->nullable();
                $table->decimal('sgst_amount', 12, 2)->nullable();
                $table->decimal('igst_amount', 12, 2)->nullable();
                $table->string('payment_status')->nullable();
                $table->decimal('amount_paid', 12, 2)->default(0);
                $table->text('notes')->nullable();
                $table->foreignId('recorded_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchasing_documents')) {
            Schema::create('purchasing_documents', function (Blueprint $table): void {
                $table->id();
                $table->string('document_type');
                $table->string('related_type');
                $table->unsignedBigInteger('related_id');
                $table->string('disk');
                $table->string('path');
                $table->string('original_filename')->nullable();
                $table->string('mime_type')->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->foreignId('uploaded_by_user_id')->nullable();
                $table->timestamp('uploaded_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchase_payments')) {
            Schema::create('purchase_payments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('supplier_invoice_id');
                $table->decimal('amount', 12, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchasing_audit_logs')) {
            Schema::create('purchasing_audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->nullable();
                $table->string('event');
                $table->string('auditable_type');
                $table->unsignedBigInteger('auditable_id');
                $table->json('old_values')->nullable();
                $table->json('new_values')->nullable();
                $table->string('ip_address')->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }
}
