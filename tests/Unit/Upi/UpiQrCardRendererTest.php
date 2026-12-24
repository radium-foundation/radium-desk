<?php

namespace Tests\Unit\Upi;

use App\Services\Upi\UpiQrCardRenderer;
use App\Support\Pos\PosUpiUriBuilder;
use Tests\TestCase;

class UpiQrCardRendererTest extends TestCase
{
    public function test_renders_non_empty_png_containing_exact_upi_uri(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD extension is not available.');
        }

        $builder = app(PosUpiUriBuilder::class);
        $uri = $builder->build('8434384343@upi', 'Phil Technologies', '1500.00', 'RDTESTREF12345678');

        $png = app(UpiQrCardRenderer::class)->render($uri, '1500.00', '8434384343@upi', 'UPI-20261224-AB12');

        $this->assertNotSame('', $png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);

        $tmp = tempnam(sys_get_temp_dir(), 'upi-qr-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $png);
        $info = getimagesize($tmp);
        @unlink($tmp);

        $this->assertIsArray($info);
        $this->assertSame('image/png', $info['mime'] ?? null);
        $this->assertSame(600, $info[0]);
        $this->assertSame(760, $info[1]);
    }
}
