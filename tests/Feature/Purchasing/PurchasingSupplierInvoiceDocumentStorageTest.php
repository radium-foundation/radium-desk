<?php

namespace Tests\Feature\Purchasing;

use App\Enums\PurchaseOrderStatus;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PurchasingSupplierInvoiceDocumentStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->editor = User::factory()->create(['is_active' => true]);
        $this->editor->givePermissionTo([
            RolePermissionSeeder::PERMISSION_PURCHASE_VIEW,
            RolePermissionSeeder::PERMISSION_PURCHASE_EDIT,
            RolePermissionSeeder::PERMISSION_PURCHASE_INVOICE,
        ]);
    }

    public function test_supplier_invoice_upload_uses_r2_when_configured_and_download_presigns(): void
    {
        $this->configureR2();
        Http::fake([
            'accountid.r2.cloudflarestorage.com/*' => Http::response('', 200),
        ]);

        [$po] = $this->createSentPurchaseOrder();

        $this->actingAs($this->editor)
            ->post(route('purchasing.supplier-invoices.store', $po), [
                'supplier_invoice_number' => 'INV-R2-001',
                'invoice_date' => now()->toDateString(),
                'invoice_amount' => '100.00',
                'document' => UploadedFile::fake()->create('invoice.pdf', 64, 'application/pdf'),
            ])
            ->assertRedirect();

        $invoice = SupplierInvoice::query()->where('supplier_invoice_number', 'INV-R2-001')->firstOrFail();
        $document = PurchasingDocument::query()
            ->where('related_type', SupplierInvoice::class)
            ->where('related_id', $invoice->id)
            ->firstOrFail();

        $this->assertSame('r2', $document->disk);
        $this->assertStringStartsWith('purchasing/supplier-invoices/', $document->path);
        $this->assertStringContainsString('/inv-'.$invoice->id.'-', $document->path);
        $this->assertStringEndsWith('.pdf', $document->path);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), 'purchasing/supplier-invoices/'));

        $redirect = $this->actingAs($this->editor)
            ->get(route('purchasing.supplier-invoices.documents.download', [$invoice, $document]))
            ->assertRedirect();

        $target = $redirect->headers->get('Location');
        $this->assertNotNull($target);
        $this->assertStringContainsString('accountid.r2.cloudflarestorage.com/radium-desk-private/', $target);
        $this->assertStringContainsString('purchasing/supplier-invoices/', $target);
        $this->assertStringContainsString('X-Amz-Signature=', $target);
    }

    public function test_supplier_invoice_upload_falls_back_to_local_when_r2_not_configured(): void
    {
        Storage::fake('local');
        config(['r2.endpoint' => '']);

        [$po] = $this->createSentPurchaseOrder();

        $this->actingAs($this->editor)
            ->post(route('purchasing.supplier-invoices.store', $po), [
                'supplier_invoice_number' => 'INV-LOCAL-001',
                'invoice_date' => now()->toDateString(),
                'invoice_amount' => '50.00',
                'document' => UploadedFile::fake()->create('invoice.pdf', 32, 'application/pdf'),
            ])
            ->assertRedirect();

        $invoice = SupplierInvoice::query()->where('supplier_invoice_number', 'INV-LOCAL-001')->firstOrFail();
        $document = PurchasingDocument::query()
            ->where('related_id', $invoice->id)
            ->firstOrFail();

        $this->assertSame('local', $document->disk);
        $this->assertStringStartsWith('private/purchasing/supplier-invoices/'.$invoice->id.'/', $document->path);
        Storage::disk('local')->assertExists($document->path);

        $this->actingAs($this->editor)
            ->get(route('purchasing.supplier-invoices.documents.download', [$invoice, $document]))
            ->assertOk();
    }

    public function test_existing_local_supplier_invoice_document_downloads_when_r2_is_configured(): void
    {
        Storage::fake('local');
        $this->configureR2();

        [$po] = $this->createSentPurchaseOrder();
        $invoice = SupplierInvoice::query()->create([
            'vendor_id' => $po->vendor_id,
            'purchase_order_id' => $po->id,
            'supplier_invoice_number' => 'INV-LEGACY',
            'invoice_date' => now()->toDateString(),
            'invoice_amount' => '25.00',
            'recorded_by_user_id' => $this->editor->id,
        ]);

        $path = 'private/purchasing/supplier-invoices/'.$invoice->id.'/legacy.pdf';
        Storage::disk('local')->put($path, '%PDF-legacy');

        $document = PurchasingDocument::query()->create([
            'document_type' => 'supplier_invoice',
            'related_type' => SupplierInvoice::class,
            'related_id' => $invoice->id,
            'disk' => 'local',
            'path' => $path,
            'original_filename' => 'legacy.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_by_user_id' => $this->editor->id,
            'uploaded_at' => now(),
        ]);

        $this->actingAs($this->editor)
            ->get(route('purchasing.supplier-invoices.documents.download', [$invoice, $document]))
            ->assertOk();
    }

    private function configureR2(): void
    {
        config([
            'r2.endpoint' => 'https://accountid.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'TESTACCESSKEY',
            'r2.secret_access_key' => 'TESTSECRETKEY',
            'r2.region' => 'auto',
        ]);
    }

    /**
     * @return array{0: PurchaseOrder}
     */
    private function createSentPurchaseOrder(): array
    {
        $this->ensurePurchasingTables();

        $vendor = Vendor::query()->create([
            'vendor_code' => 'V-DOC',
            'business_name' => 'Doc Vendor',
            'is_active' => true,
        ]);
        $branch = InventoryBranch::query()->create([
            'code' => 'DOC-BR',
            'name' => 'Doc Branch',
            'is_active' => true,
        ]);
        $product = InventoryProduct::query()->create([
            'sku' => 'DOC-PROD',
            'name' => 'Doc Product',
            'gst_percentage' => 18,
            'unit_cost' => 50,
            'is_active' => true,
        ]);
        $po = PurchaseOrder::query()->create([
            'po_number' => 'PO-DOC-'.uniqid(),
            'vendor_id' => $vendor->id,
            'branch_id' => $branch->id,
            'po_date' => now()->toDateString(),
            'status' => PurchaseOrderStatus::Sent,
            'subtotal' => 50,
            'tax_total' => 9,
            'grand_total' => 59,
            'sent_at' => now(),
        ]);
        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'sku' => $product->sku,
            'quantity_ordered' => 1,
            'unit_cost' => 50,
            'tax_rate' => 18,
            'discount_amount' => 0,
            'line_total' => 59,
        ]);

        return [$po];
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
                $table->foreignId('created_by_user_id')->nullable();
                $table->foreignId('updated_by_user_id')->nullable();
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

        if (! Schema::hasTable('purchase_payments')) {
            Schema::create('purchase_payments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('supplier_invoice_id');
                $table->decimal('amount', 12, 2)->default(0);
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
