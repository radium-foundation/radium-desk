<?php

namespace Tests\Feature\Dashboard;

use Tests\TestCase;

class HardwareMultiItemButtonStyleTest extends TestCase
{
    public function test_multi_item_product_and_serial_toggles_reset_native_button_chrome(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $product = (string) file_get_contents(resource_path('views/dashboard/partials/hardware-product-cell.blade.php'));
        $serial = (string) file_get_contents(resource_path('views/inventory/hardware-fulfilments/fragments/serial-summary.blade.php'));

        $this->assertMatchesRegularExpression(
            '/\.dashboard-hardware-product--more,\s*\.hardware-serial-summary__toggle\s*\{[^}]*appearance:\s*none;[^}]*background:\s*transparent;[^}]*border:\s*0;[^}]*padding:\s*0;[^}]*text-align:\s*left;[^}]*font:\s*inherit;[^}]*color:\s*inherit;[^}]*cursor:\s*pointer;/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\.dashboard-hardware-product--more:focus-visible,\s*\.hardware-serial-summary__toggle:focus-visible\s*\{[^}]*outline:\s*2px solid/s',
            $css,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\.dashboard-hardware-product--more,\s*\.hardware-serial-summary__toggle\s*\{[^}]*border:\s*[1-9]/s',
            $css,
        );

        $this->assertStringContainsString('class="dashboard-hardware-product dashboard-hardware-product--more"', $product);
        $this->assertStringContainsString('data-hardware-product-detail', $product);
        $this->assertStringContainsString('<button type="button"', $product);

        $this->assertStringContainsString('data-hardware-serial-toggle', $serial);
        $this->assertStringContainsString('hardware-serial-summary__toggle', $serial);
        $this->assertStringContainsString('<button type="button"', $serial);
    }
}
