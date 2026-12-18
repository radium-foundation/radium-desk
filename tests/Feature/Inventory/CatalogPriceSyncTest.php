<?php

namespace Tests\Feature\Inventory;

use App\Enums\CatalogPriceSyncStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Jobs\SyncStorefrontCatalogPriceJob;
use App\Models\CatalogPriceSyncLog;
use App\Models\ChannelSkuMap;
use App\Models\InventoryProduct;
use App\Models\User;
use App\Services\Inventory\CatalogPriceSyncService;
use App\Services\RadiumBox\RadiumBoxCatalogPriceClient;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CatalogPriceSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'radiumbox.catalog_price_sync.enabled' => true,
            'order_lookup.spokes.radiumbox_com.enabled' => true,
            'order_lookup.spokes.radiumbox_com.base_url' => 'https://radiumbox.test',
            'order_lookup.spokes.radiumbox_com.token' => 'desk-sync-token',
        ]);
    }

    public function test_product_update_dispatches_sync_job_when_mapped_and_enabled(): void
    {
        Queue::fake();

        $product = $this->mappedProduct();
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 10099))
            ->assertRedirect(route('inventory.products.edit', $product));

        Queue::assertPushed(SyncStorefrontCatalogPriceJob::class, function (SyncStorefrontCatalogPriceJob $job) use ($product): bool {
            return $job->inventoryProductId === $product->id && $job->radiumboxModelId === 1753;
        });
    }

    public function test_product_update_does_not_dispatch_when_unmapped(): void
    {
        Queue::fake();

        $product = InventoryProduct::query()->create([
            'sku' => 'UNMAPPED',
            'name' => 'Unmapped Product',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_active' => true,
        ]);
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), $this->productPayload($product))
            ->assertRedirect();

        Queue::assertNothingPushed();
    }

    public function test_job_sends_inclusive_price_with_deterministic_idempotency_key(): void
    {
        Http::fake([
            'radiumbox.test/api/integrations/v1/catalog-prices' => Http::response([
                'status' => 201,
                'message' => 'Catalog price updated',
                'data' => [
                    'publish_price' => 10099,
                    'selling_price' => 8558.47,
                    'liveprice' => 10099,
                    'gst_percentage' => 18,
                    'effective_at' => now()->toIso8601String(),
                ],
            ], 201),
        ]);

        $product = $this->mappedProduct(['unit_price' => 10099]);
        $expectedKey = CatalogPriceSyncService::idempotencyKey($product->id, 10099, 18);

        app(CatalogPriceSyncService::class)->syncProduct($product->id, 1753);

        Http::assertSent(function ($request) use ($expectedKey): bool {
            return $request->url() === 'https://radiumbox.test/api/integrations/v1/catalog-prices'
                && $request['publish_price'] === 10099.0
                && $request['model_id'] === 1753
                && $request['idempotency_key'] === $expectedKey
                && $request['storefront_sellable'] === true
                && $request['rd_service_available'] === true
                && $request['amc_available'] === true
                && $request->hasHeader('Idempotency-Key', $expectedKey);
        });

        $log = CatalogPriceSyncLog::query()->firstOrFail();
        $this->assertSame(CatalogPriceSyncStatus::Synced, $log->status);
        $this->assertSame('10099.00', (string) $log->applied_publish_price);
        $this->assertSame(10099, $log->applied_liveprice);
    }

    public function test_idempotency_key_is_deterministic(): void
    {
        $this->assertSame(
            'desk-catalog-price:90:10099.00:18.00',
            CatalogPriceSyncService::idempotencyKey(90, 10099, 18),
        );
    }

    public function test_failure_is_recorded_and_shown_in_edit_ui(): void
    {
        Http::fake([
            'radiumbox.test/api/integrations/v1/catalog-prices' => Http::response([
                'status' => 422,
                'message' => 'Catalog model not found',
            ], 422),
        ]);

        $product = $this->mappedProduct(['unit_price' => 10099]);
        $user = $this->inventoryManager();

        app(CatalogPriceSyncService::class)->syncProduct($product->id, 1753);

        $log = CatalogPriceSyncLog::query()->firstOrFail();
        $this->assertSame(CatalogPriceSyncStatus::Failed, $log->status);
        $this->assertSame('Catalog model not found', $log->error_summary);

        $this->actingAs($user)
            ->get(route('inventory.products.edit', $product))
            ->assertOk()
            ->assertSee('Storefront price not updated')
            ->assertSee('Catalog model not found')
            ->assertSee('Retry storefront sync');
    }

    public function test_retry_route_queues_sync_job(): void
    {
        Queue::fake();

        $product = $this->mappedProduct();
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->post(route('inventory.products.retry-storefront-sync', $product))
            ->assertRedirect(route('inventory.products.edit', $product));

        Queue::assertPushed(SyncStorefrontCatalogPriceJob::class);
    }

    public function test_existing_product_update_validation_is_unchanged(): void
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'RBTESTSKU',
            'name' => 'Test Product',
            'gst_percentage' => 18,
            'unit_price' => 500,
            'is_active' => true,
        ]);
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 750))
            ->assertRedirect()
            ->assertSessionHas('status', 'Product updated.');

        $this->assertSame('750.00', (string) $product->fresh()->unit_price);
    }

    public function test_saving_mrp_above_unit_price_persists_and_syncs_mrp_in_payload(): void
    {
        Queue::fake();

        $product = $this->mappedProduct(['unit_price' => 1000]);
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 1000) + ['mrp' => 1599])
            ->assertRedirect(route('inventory.products.edit', $product))
            ->assertSessionHas('status', 'Product updated.');

        $fresh = $product->fresh();
        $this->assertSame('1000.00', (string) $fresh->unit_price);
        $this->assertSame('1599.00', (string) $fresh->mrp);

        Queue::assertPushed(SyncStorefrontCatalogPriceJob::class, function (SyncStorefrontCatalogPriceJob $job) use ($product): bool {
            return $job->inventoryProductId === $product->id && $job->radiumboxModelId === 1753;
        });

        Http::fake([
            'radiumbox.test/api/integrations/v1/catalog-prices' => Http::response([
                'status' => 201,
                'message' => 'Catalog price updated',
                'data' => [
                    'publish_price' => 1000,
                    'selling_price' => 847.46,
                    'liveprice' => 1000,
                    'gst_percentage' => 18,
                    'max_price' => '1599',
                    'effective_at' => now()->toIso8601String(),
                ],
            ], 201),
        ]);

        $result = app(RadiumBoxCatalogPriceClient::class)->syncCatalogPrice(
            deskProductId: $fresh->id,
            modelId: 1753,
            publishPrice: 1000,
            gstPercentage: 18,
            idempotencyKey: CatalogPriceSyncService::idempotencyKey($fresh->id, 1000, 18),
            mrp: $fresh->mrp !== null ? round((float) $fresh->mrp, 2) : null,
        );

        $this->assertSame(1000.0, $result['publish_price']);
        $this->assertSame(1000, $result['liveprice']);
        $this->assertSame(18.0, $result['gst_percentage']);
        $this->assertSame('1599', $result['max_price']);

        Http::assertSent(function ($request) use ($fresh): bool {
            $payload = $request->data();

            return $request->url() === 'https://radiumbox.test/api/integrations/v1/catalog-prices'
                && $payload['publish_price'] === 1000.0
                && $payload['gst_percentage'] === 18.0
                && $payload['mrp'] === 1599.0
                && $payload['storefront_sellable'] === true
                && $payload['rd_service_available'] === true
                && $payload['amc_available'] === true
                && $payload['desk_product_id'] === $fresh->id;
        });

        app(CatalogPriceSyncService::class)->syncProduct($fresh->id, 1753);

        $log = CatalogPriceSyncLog::query()->latest('id')->firstOrFail();
        $this->assertSame(CatalogPriceSyncStatus::Synced, $log->status);
        $this->assertSame('1000.00', (string) $log->applied_publish_price);
        $this->assertSame(1000, $log->applied_liveprice);

        $this->actingAs($user)
            ->get(route('inventory.products.edit', $fresh))
            ->assertOk()
            ->assertSee('MRP (₹)')
            ->assertSee('Optional printed-box MRP. Must be higher than Unit Price to show discount on RadiumBox.com.', false);

        $this->actingAs($user)
            ->get(route('inventory.products.index'))
            ->assertOk()
            ->assertSee('MRP (₹)')
            ->assertSee('1599.00');
    }

    public function test_mrp_at_or_below_unit_price_is_rejected(): void
    {
        Queue::fake();

        $product = $this->mappedProduct(['unit_price' => 1000]);
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->from(route('inventory.products.edit', $product))
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 1000) + ['mrp' => 1000])
            ->assertRedirect(route('inventory.products.edit', $product))
            ->assertSessionHasErrors([
                'mrp' => 'MRP must be higher than Unit Price.',
            ]);

        $this->actingAs($user)
            ->from(route('inventory.products.edit', $product))
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 1000) + ['mrp' => 999.99])
            ->assertRedirect(route('inventory.products.edit', $product))
            ->assertSessionHasErrors([
                'mrp' => 'MRP must be higher than Unit Price.',
            ]);

        $this->assertNull($product->fresh()->mrp);
        Queue::assertNothingPushed();
    }

    public function test_updating_only_mrp_still_dispatches_storefront_sync(): void
    {
        Queue::fake();

        $product = $this->mappedProduct(['unit_price' => 1000, 'mrp' => 1400]);
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 1000) + ['mrp' => 1800])
            ->assertRedirect()
            ->assertSessionHas('status', 'Product updated.');

        $fresh = $product->fresh();
        $this->assertSame('1000.00', (string) $fresh->unit_price);
        $this->assertSame('1800.00', (string) $fresh->mrp);
        Queue::assertPushed(SyncStorefrontCatalogPriceJob::class);
    }

    public function test_clearing_mrp_dispatches_sync_and_sends_null(): void
    {
        Queue::fake();

        $product = $this->mappedProduct(['unit_price' => 1000, 'mrp' => 1800]);
        $user = $this->inventoryManager();

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), $this->productPayload($product, unitPrice: 1000) + ['mrp' => ''])
            ->assertRedirect()
            ->assertSessionHas('status', 'Product updated.');

        $this->assertNull($product->fresh()->mrp);
        Queue::assertPushed(SyncStorefrontCatalogPriceJob::class);

        $zeroProduct = InventoryProduct::query()->create([
            'sku' => 'RBCLEARED',
            'name' => 'Cleared MRP Product',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'mrp' => 1700,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        ChannelSkuMap::query()->create([
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'model_id' => 1754,
            'inventory_product_id' => $zeroProduct->id,
            'catalog_sku' => 'RBCLEARED',
            'channel_sku' => '1754',
        ]);

        $this->actingAs($user)
            ->put(route('inventory.products.update', $zeroProduct), $this->productPayload($zeroProduct, unitPrice: 1000) + ['mrp' => 0])
            ->assertRedirect()
            ->assertSessionHas('status', 'Product updated.');

        $this->assertNull($zeroProduct->fresh()->mrp);

        Http::fake([
            'radiumbox.test/api/integrations/v1/catalog-prices' => Http::response([
                'status' => 201,
                'message' => 'Catalog price updated',
                'data' => [
                    'publish_price' => 1000,
                    'selling_price' => 847.46,
                    'liveprice' => 1000,
                    'gst_percentage' => 18,
                    'max_price' => null,
                    'effective_at' => now()->toIso8601String(),
                ],
            ], 201),
        ]);

        app(CatalogPriceSyncService::class)->syncProduct($product->fresh()->id, 1753);

        Http::assertSent(function ($request) use ($product): bool {
            $payload = $request->data();

            return array_key_exists('mrp', $payload)
                && $payload['mrp'] === null
                && $payload['publish_price'] === 1000.0
                && $payload['desk_product_id'] === $product->id
                && $payload['model_id'] === 1753;
        });

        $result = app(RadiumBoxCatalogPriceClient::class)->syncCatalogPrice(
            deskProductId: $product->id,
            modelId: 1753,
            publishPrice: 1000,
            gstPercentage: 18,
            idempotencyKey: 'desk-catalog-price-clear',
            mrp: null,
        );
        $this->assertNull($result['max_price']);
        $this->assertSame(1000.0, $result['publish_price']);
    }

    public function test_catalog_price_client_accepts_response_without_max_price(): void
    {
        Http::fake([
            'radiumbox.test/api/integrations/v1/catalog-prices' => Http::response([
                'status' => 201,
                'message' => 'Catalog price updated',
                'data' => [
                    'publish_price' => 10099,
                    'selling_price' => 8558.47,
                    'liveprice' => 10099,
                    'gst_percentage' => 18,
                    'effective_at' => now()->toIso8601String(),
                ],
            ], 201),
        ]);

        $result = app(RadiumBoxCatalogPriceClient::class)->syncCatalogPrice(
            deskProductId: 90,
            modelId: 1753,
            publishPrice: 10099,
            gstPercentage: 18,
            idempotencyKey: CatalogPriceSyncService::idempotencyKey(90, 10099, 18),
        );

        $this->assertSame(10099.0, $result['publish_price']);
        $this->assertSame(8558.47, $result['selling_price']);
        $this->assertSame(10099, $result['liveprice']);
        $this->assertSame(18.0, $result['gst_percentage']);
        $this->assertNull($result['max_price']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function mappedProduct(array $overrides = []): InventoryProduct
    {
        $product = InventoryProduct::query()->create(array_merge([
            'sku' => 'RBSMOOTHED',
            'name' => 'Smooth Edges MBP-401 Desktop Barcode Printer',
            'gst_percentage' => 18,
            'unit_price' => 9499,
            'is_serialized' => true,
            'is_active' => true,
        ], $overrides));

        ChannelSkuMap::query()->create([
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'model_id' => 1753,
            'inventory_product_id' => $product->id,
            'catalog_sku' => 'RBSMBARPRI',
            'channel_sku' => '1753',
        ]);

        return $product;
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(InventoryProduct $product, ?float $unitPrice = null): array
    {
        return [
            'sku' => $product->sku,
            'name' => $product->name,
            'gst_percentage' => $product->gst_percentage,
            'unit_price' => $unitPrice ?? $product->unit_price,
            'is_serialized' => (bool) $product->is_serialized,
            'tracks_batch' => (bool) $product->tracks_batch,
            'is_active' => (bool) $product->is_active,
            'sell_on_radiumbox' => (bool) ($product->sell_on_radiumbox ?? true),
            'rd_service_available' => (bool) ($product->rd_service_available ?? true),
            'amc_available' => (bool) ($product->amc_available ?? true),
        ];
    }

    private function inventoryManager(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user;
    }
}
