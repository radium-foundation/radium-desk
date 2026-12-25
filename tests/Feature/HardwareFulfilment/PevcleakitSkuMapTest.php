<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\StatutoryInvoiceChannel;
use App\Models\InventoryProduct;
use App\Services\HardwareFulfilment\HardwareSkuMapService;
use App\Support\Inventory\InventorySkuAlias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RadiumboxHardwareSkuMapTestCatalog;
use Tests\TestCase;

class PevcleakitSkuMapTest extends TestCase
{
    use RadiumboxHardwareSkuMapTestCatalog;
    use RefreshDatabase;

    public function test_pevcleakit_resolves_to_rbevolisck(): void
    {
        $this->reloadHardwareFulfilmentConfigFromDisk();
        $this->seedDeskInventoryProductsForConfiguredMaps();
        InventoryProduct::query()->firstOrCreate(
            ['sku' => 'RBEVOLISCK'],
            [
                'name' => 'Evolis High Trust Regular Cleaning Kit',
                'hsn_code' => '3402',
                'gst_percentage' => 18,
                'unit_price' => 799,
                'is_serialized' => false,
                'is_active' => true,
            ],
        );

        $this->artisan('desk:seed-radiumbox-hardware-sku-maps', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame('RBEVOLISCK', InventorySkuAlias::canonical('PEVCLEAKIT'));

        $byModel = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            342,
        );
        $this->assertSame('RBEVOLISCK', $byModel->sku);

        $bySku = app(HardwareSkuMapService::class)->findProductByCatalogSku(
            StatutoryInvoiceChannel::RadiumBoxCom,
            'PEVCLEAKIT',
        );
        $this->assertSame('RBEVOLISCK', $bySku?->sku);
    }
}
