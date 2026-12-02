<?php

namespace Tests\Unit\Customer360;

use App\Support\Customer360\Customer360OverflowMenuLucideIcon;
use PHPUnit\Framework\TestCase;

class Customer360OverflowMenuLucideIconTest extends TestCase
{
    public function test_contact_icons_render_artwork_not_empty_circle_fallback(): void
    {
        foreach (['mail', 'message-circle', 'message-square'] as $icon) {
            $html = Customer360OverflowMenuLucideIcon::render($icon);
            $this->assertStringContainsString('<svg', $html);
            $this->assertStringNotContainsString('cx="12" cy="12" r="10"/>', $html);
        }
    }
}
