<?php

namespace Tests\Unit\Navigation;

use Tests\TestCase;

class SidebarDefaultCollapsedLayoutTest extends TestCase
{
    public function test_app_layout_does_not_restore_sidebar_expanded_from_local_storage(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertNotFalse($layout);
        $this->assertStringNotContainsString('radium.sidebarExpanded', $layout);
        $this->assertDoesNotMatchRegularExpression(
            '/localStorage\.getItem\([^)]*sidebar/i',
            $layout,
        );
    }
}