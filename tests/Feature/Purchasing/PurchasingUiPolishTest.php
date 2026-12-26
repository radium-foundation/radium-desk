<?php

namespace Tests\Feature\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchasePaymentStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasingDocument;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PurchasingUiPolishTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->viewer = User::factory()->create(['is_active' => true]);
        $this->viewer->givePermissionTo([
            RolePermissionSeeder::PERMISSION_PURCHASE_VIEW,
            RolePermissionSeeder::PERMISSION_PURCHASE_INVOICE,
        ]);
    }

    public function test_purchase_orders_index_shows_invoice_column_with_pending_upload_and_recorded_states(): void
    {
        $pendingPo = $this->createPurchaseOrder(PurchaseOrderStatus::Received, 'PO-P36-PENDING', 100, 18, 118);
        $recordedPo = $this->createPurchaseOrder(PurchaseOrderStatus::Sent, 'PO-P36-RECORDED', 200, 36, 236);
        SupplierInvoice::query()->create([
            'vendor_id' => $recordedPo->vendor_id,
            'purchase_order_id' => $recordedPo->id,
            'supplier_invoice_number' => 'INV-P36-001',
            'invoice_date' => now()->toDateString(),
            'invoice_amount' => 236,
            'payment_status' => PurchasePaymentStatus::Unpaid,
        ]);

        $response = $this->actingAs($this->viewer)
            ->get(route('purchasing.purchase-orders.index'))
            ->assertOk();

        $html = (string) $response->getContent();
        $this->assertStringContainsString('>Invoice</th>', $html);
        $this->assertStringContainsString('Pending', $html);
        $this->assertStringContainsString(
            route('purchasing.supplier-invoices.create', $pendingPo),
            $html,
        );
        $this->assertStringContainsString('Recorded', $html);
        $this->assertStringContainsString(
            route('purchasing.purchase-orders.show', ['purchaseOrder' => $recordedPo, 'tab' => 'payments']),
            $html,
        );
    }

    public function test_supplier_invoice_create_renders_po_summary_and_prefilled_amounts(): void
    {
        $po = $this->createPurchaseOrder(PurchaseOrderStatus::Sent, 'PO-P36-CREATE', 250.5, 45.09, 295.59);

        $this->actingAs($this->viewer)
            ->get(route('purchasing.supplier-invoices.create', $po))
            ->assertOk()
            ->assertSee($po->vendor->business_name)
            ->assertSee('₹250.50', false)
            ->assertSee('₹45.09', false)
            ->assertSee('₹295.59', false)
            ->assertSee('Grand total incl. GST (prefilled from PO, editable)', false)
            ->assertSee('Pre-tax subtotal (prefilled from PO, editable)', false)
            ->assertSee('name="invoice_amount"', false)
            ->assertSee('value="295.59"', false)
            ->assertSee('value="250.50"', false)
            ->assertSee('Back to PO', false)
            ->assertSee('PDF or image, max 10 MB.', false);
    }

    public function test_supplier_invoices_index_renders_search_upload_via_po_and_file_indicator(): void
    {
        $po = $this->createPurchaseOrder(PurchaseOrderStatus::Received, 'PO-P36-IDX', 10, 1.8, 11.8);
        $withFile = SupplierInvoice::query()->create([
            'vendor_id' => $po->vendor_id,
            'purchase_order_id' => $po->id,
            'supplier_invoice_number' => 'INV-WITH-DOC',
            'invoice_date' => now()->toDateString(),
            'invoice_amount' => 11.8,
            'payment_status' => PurchasePaymentStatus::Unpaid,
        ]);
        $withoutFile = SupplierInvoice::query()->create([
            'vendor_id' => $po->vendor_id,
            'purchase_order_id' => $po->id,
            'supplier_invoice_number' => 'INV-NO-DOC',
            'invoice_date' => now()->toDateString(),
            'invoice_amount' => 5,
            'payment_status' => PurchasePaymentStatus::Paid,
        ]);
        PurchasingDocument::query()->create([
            'document_type' => 'supplier_invoice',
            'related_type' => SupplierInvoice::class,
            'related_id' => $withFile->id,
            'disk' => 'local',
            'path' => 'private/purchasing/supplier-invoices/'.$withFile->id.'/invoice.pdf',
            'original_filename' => 'invoice.pdf',
        ]);

        $this->actingAs($this->viewer)
            ->get(route('purchasing.supplier-invoices.index'))
            ->assertOk()
            ->assertSee('Search invoice number...', false)
            ->assertSee('Upload via PO', false)
            ->assertSee(route('purchasing.purchase-orders.index'), false)
            ->assertSee('Attached', false)
            ->assertSee('No file', false);

        $this->actingAs($this->viewer)
            ->get(route('purchasing.supplier-invoices.index', ['q' => 'INV-WITH-DOC']))
            ->assertOk()
            ->assertSee('INV-WITH-DOC')
            ->assertDontSee('INV-NO-DOC');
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
                $table->string('status')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('supplier_invoices')) {
            Schema::create('supplier_invoices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('vendor_id');
                $table->foreignId('purchase_order_id');
                $table->string('supplier_invoice_number')->nullable();
                $table->date('invoice_date')->nullable();
                $table->decimal('invoice_amount', 12, 2)->default(0);
                $table->string('payment_status')->nullable();
                $table->decimal('amount_paid', 12, 2)->default(0);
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
                $table->timestamps();
            });
        }
    }
}