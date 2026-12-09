<?php

namespace Tests\Unit\Customer360;

use App\Support\Customer360\ServiceCaseEmailTemplateCatalog;
use Tests\TestCase;

class ServiceCaseEmailTemplateCatalogTest extends TestCase
{
    public function test_templates_cover_the_composer_set_and_interpolate_safely(): void
    {
        $catalog = app(ServiceCaseEmailTemplateCatalog::class);
        $keys = array_column($catalog->definitions(), 'key');

        $this->assertSame([
            'blank',
            'order_confirmation',
            'hardware_tracking',
            'rd_service_activation',
            'refund_wallet',
        ], $keys);

        $filled = $catalog->interpolate('rd_service_activation', [
            'customer_name' => '<b>Ravi</b>',
            'order_id' => "RD100\n",
            'case_reference' => 'SC-1',
            'serial' => '',
            'email' => 'ravi@example.com',
        ]);

        $this->assertSame('rd_service_activation', $filled['template_key']);
        $this->assertSame('RD Service activation for RD100', $filled['subject']);
        $this->assertStringContainsString('Hello Ravi,', $filled['body']);
        $this->assertStringNotContainsString('<b>', $filled['body']);
        $this->assertStringContainsString('Serial on file: —', $filled['body']);

        $blank = $catalog->interpolate('blank', ['customer_name' => 'Ravi']);
        $this->assertSame('blank', $blank['template_key']);
        $this->assertSame('', $blank['subject']);
        $this->assertSame('', $blank['body']);
    }
}
