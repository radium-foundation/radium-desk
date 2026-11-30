<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Support\HardwareFulfilment\HardwareWorkspaceActionDisplay;
use PHPUnit\Framework\TestCase;

class HardwareWorkspaceActionDisplayTest extends TestCase
{
    public function test_ship_and_generate_label_compacts_for_display_only(): void
    {
        $this->assertSame(
            'Ship & Label',
            HardwareWorkspaceActionDisplay::compactLabel('Ship & Generate Label'),
        );
    }

    public function test_other_actions_pass_through(): void
    {
        $this->assertSame('Allocate Serial', HardwareWorkspaceActionDisplay::compactLabel('Allocate Serial'));
    }
}
